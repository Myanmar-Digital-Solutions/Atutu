<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanExport;
use App\Modules\DocScan\Models\DocScanPage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Builds the file a member hands over, and remembers that it was built.
 *
 * An export is a row with bytes behind it rather than a streamed response because the
 * expensive half of this vertical is assembling a PDF out of scans: a member who is
 * emailing a contract from a phone with one bar of signal must be able to tap the same
 * download again in ten minutes without paying for the render twice. Each row therefore
 * owns its own file and its own expiry, and a failed build has somewhere to say why.
 *
 * Nothing is re-encoded on the way in. `ImagePdf` copies the JPEG bytes straight into a
 * DCTDecode image, so a page that was sharpened once is not sharpened a second time by the
 * container — which is the difference between a scan that stays readable and one that turns
 * to mush after three exports.
 */
class DocScanExportService
{
    public function __construct(
        private readonly DocScanStorage $storage,
        private readonly DocScanQuotas $quotas,
    ) {}

    /**
     * A ready file for a document, reusing the last build when nothing has changed.
     *
     * @param  array<string, mixed>  $options
     */
    public function build(DocScanDocument $document, string $kind, array $options = []): DocScanExport
    {
        if (! in_array($kind, DocScanExport::KINDS, true)) {
            throw new RuntimeException("Unknown export kind [{$kind}].");
        }

        if ($kind === DocScanExport::KIND_ARCHIVE && ! $this->quotas->limits($document->owner)['batch_export']) {
            throw new RuntimeException('Bulk exports are part of the premium scanner.');
        }

        $pages = $document->pages()->orderBy('position')->get();

        if ($pages->isEmpty()) {
            throw new RuntimeException('This document has no pages yet.');
        }

        $signature = $this->signature($kind, $pages, $options);
        $existing = $document->exports()->where('kind', $kind)->latest('id')->first();

        if ($existing?->isReadable() && (($existing->options['signature'] ?? null) === $signature) && $this->stillThere($existing)) {
            return $existing;
        }

        $export = DocScanExport::create([
            'document_id' => $document->id,
            'user_id' => $document->user_id,
            'kind' => $kind,
            'disk' => $this->storage->diskName(),
            'path' => 'pending',
            'status' => DocScanExport::STATUS_PENDING,
            'options' => ['signature' => $signature] + $options,
            'expires_at' => now()->addMinutes((int) config('atutu.docscan.export.ttl_minutes', 1440)),
        ]);

        try {
            [$bytes, $mime, $extension] = $this->render($document, $pages, $kind, $options);
        } catch (\Throwable $error) {
            $export->forceFill([
                'status' => DocScanExport::STATUS_FAILED,
                'error' => Str::limit($error->getMessage(), 240),
            ])->save();

            Log::warning('DocScan export failed', [
                'document' => $document->number,
                'kind' => $kind,
                'error' => $error->getMessage(),
            ]);

            throw $error;
        }

        $filename = $this->filename($document, $kind, $extension);
        $path = $this->storage->putExport($bytes, (int) $document->user_id, (int) $document->id, pathinfo($filename, PATHINFO_FILENAME), $extension);

        $export->forceFill([
            'path' => $path,
            'mime' => $mime,
            'filename' => $filename,
            'bytes' => strlen($bytes),
            'status' => DocScanExport::STATUS_READY,
        ])->save();

        if ($existing && $existing->id !== $export->id && $this->stillThere($existing)) {
            $this->storage->delete($existing->path);
            $existing->forceFill(['status' => DocScanExport::STATUS_FAILED, 'error' => 'Superseded by a newer export.'])->save();
        }

        return $export;
    }

    /**
     * Several documents in one zip, which is the "batch PDF download" line in the list.
     *
     * Returned as bytes rather than stored as an export row because an export row belongs
     * to one document and a bundle spans many: giving it a document id would be a lie, and
     * leaving it without one would orphan it from every cleanup path. A member who
     * re-downloads pays the render again, which is cheaper than a stale file on a private
     * disk.
     *
     * @param  iterable<DocScanDocument>  $documents
     * @return array{bytes: string, filename: string, mime: string, count: int, skipped: int}
     */
    public function bundle(iterable $documents, string $label = 'scans'): array
    {
        $staging = tempnam(sys_get_temp_dir(), 'atutu-scans-').'.zip';
        $zip = new ZipArchive;

        if ($zip->open($staging, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not open a staging file for the archive.');
        }

        $count = 0;
        $skipped = 0;

        foreach ($documents as $document) {
            try {
                $export = $this->build($document, DocScanExport::KIND_PDF);
                $local = $this->storage->localPath($export->path);

                if ($local !== null && is_readable($local)) {
                    $zip->addFile($local, $this->filename($document, DocScanExport::KIND_PDF, 'pdf'));
                    $count++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $error) {
                // One unreadable document must not cost the member the other nine, but
                // it is said out loud in the log rather than swallowed.
                $skipped++;

                Log::warning('DocScan bundle skipped a document', [
                    'document' => $document->number,
                    'error' => $error->getMessage(),
                ]);
            }
        }

        if ($count === 0) {
            $zip->close();
            @unlink($staging);

            throw new RuntimeException('None of those documents could be exported.');
        }

        $zip->close();
        $bytes = (string) file_get_contents($staging);
        @unlink($staging);

        return [
            'bytes' => $bytes,
            'filename' => (Str::slug($label) ?: 'scans').'.zip',
            'mime' => 'application/zip',
            'count' => $count,
            'skipped' => $skipped,
        ];
    }

    /**
     * Delete exports whose window closed, which is what keeps a private disk private.
     *
     * Two clocks matter. `expires_at` is the moment a row stopped being readable, so every
     * byte after it is a scanned passport nobody is allowed to ask for again; `keep_days`
     * is how long a row survives at all, which also retires the half-built rows a crashed
     * render leaves behind. A copy the member saved into the cloud locker is separate bytes
     * on another disk and outlives both.
     *
     * @return int
     */
    public function prune(?int $keepDays = null): int
    {
        $horizon = now()->subDays($keepDays ?? (int) config('atutu.docscan.export.keep_days', 7));
        $removed = 0;

        DocScanExport::query()
            ->where(function ($rows) use ($horizon): void {
                $rows->where('created_at', '<', $horizon)
                    ->orWhere(function ($dead): void {
                        $dead->where('status', DocScanExport::STATUS_READY)
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<', now());
                    });
            })
            ->chunkById(200, function ($rows) use (&$removed): void {
                foreach ($rows as $export) {
                    $path = $this->bytesOf($export);

                    if ($path !== null) {
                        $this->storage->delete($path);
                    }

                    $export->delete();
                    $removed++;
                }
            });

        return $removed;
    }

    /**
     * The file a row actually owns. A build that never finished carries the placeholder
     * `pending` instead of a path, and there is nothing on disk to lift.
     */
    private function bytesOf(DocScanExport $export): ?string
    {
        $path = (string) $export->path;

        if ($export->status !== DocScanExport::STATUS_READY || blank($path) || $path === 'pending') {
            return null;
        }

        return $path;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     * @return array{0: string, 1: string, 2: string}
     */
    private function render(DocScanDocument $document, $pages, string $kind, array $options): array
    {
        return match ($kind) {
            DocScanExport::KIND_PDF => $this->asPdf($document, $pages, $options),
            DocScanExport::KIND_JPEG => $this->asJpeg($pages),
            DocScanExport::KIND_TEXT => $this->asText($document, $pages),
            default => $this->asZip($document, $pages, $options),
        };
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     * @return array{0: string, 1: string, 2: string}
     */
    private function asPdf(DocScanDocument $document, $pages, array $options): array
    {
        $rotate = ((int) ($options['rotate'] ?? 0)) % 360;
        $paths = [];

        foreach ($pages as $page) {
            $paths[] = $this->requireLocal($page);
        }

        $pdf = ImagePdf::make()
            ->pages($paths, $rotate)
            ->title((string) $document->title)
            ->author('Atutu member')
            ->subject(Str::title(str_replace('_', ' ', (string) $document->doc_type)))
            ->render();

        return [$pdf, 'application/pdf', 'pdf'];
    }

    /**
     * The single-image export: page one, which is what "send me the picture" means.
     *
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     * @return array{0: string, 1: string, 2: string}
     */
    private function asJpeg($pages): array
    {
        $page = $pages->first();
        $bytes = $this->storage->get($page->displayPath());

        if ($bytes === null) {
            throw new RuntimeException("Page {$page->id} is missing from the disk.");
        }

        return [$bytes, 'image/jpeg', 'jpg'];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     * @return array{0: string, 1: string, 2: string}
     */
    private function asText(DocScanDocument $document, $pages): array
    {
        $body = [];

        foreach ($pages as $page) {
            $text = trim((string) $page->ocr_text);

            if ($text !== '') {
                $body[] = "—— page {$page->position} ——\n".$text;
            }
        }

        if ($body === []) {
            throw new RuntimeException('No extracted text yet. Run text extraction on the pages first.');
        }

        $header = $document->title.' ('.$document->number.")\n\n";

        return [$header.implode("\n\n", $body), 'text/plain', 'txt'];
    }

    /**
     * Every page as its own JPEG inside a zip.
     *
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     * @return array{0: string, 1: string, 2: string}
     */
    private function asZip(DocScanDocument $document, $pages, array $options): array
    {
        $staging = tempnam(sys_get_temp_dir(), 'atutu-pages-').'.zip';
        $zip = new ZipArchive;

        if ($zip->open($staging, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not open a staging file for the pages.');
        }

        $slug = Str::slug((string) $document->title) ?: 'scan';

        foreach ($pages as $page) {
            $bytes = $this->storage->get($page->displayPath());

            if ($bytes === null) {
                continue;
            }

            $zip->addFromString($slug.'/page-'.str_pad((string) $page->position, 2, '0', STR_PAD_LEFT).'.jpg', $bytes);
        }

        $zip->close();
        $bytes = (string) file_get_contents($staging);
        @unlink($staging);

        unset($options);

        return [$bytes, 'application/zip', 'zip'];
    }

    /**
     * A readable path for the page, downloading to a temp file when the disk is remote.
     */
    private function requireLocal(DocScanPage $page): string
    {
        $path = $this->storage->localPath($page->displayPath());

        if ($path === null || ! is_readable($path)) {
            throw new RuntimeException("Page {$page->position} is missing from the disk.");
        }

        return $path;
    }

    private function filename(DocScanDocument $document, string $kind, string $extension): string
    {
        $base = Str::slug((string) $document->title) ?: 'document';

        return Str::limit($base, 60, '').'-'.Str::lower($document->number).'.'.$extension;
    }

    /**
     * What the bytes depend on: page ids, their sizes and the choices that change output.
     */
    private function signature(string $kind, $pages, array $options): string
    {
        $parts = [$kind, (int) ($options['rotate'] ?? 0)];

        foreach ($pages as $page) {
            $parts[] = $page->id.':'.$page->displayBytes().':'.$page->updated_at?->timestamp;
        }

        return md5(implode('|', $parts));
    }

    private function stillThere(DocScanExport $export): bool
    {
        return $export->path !== 'pending' && $this->storage->get($export->path) !== null;
    }
}
