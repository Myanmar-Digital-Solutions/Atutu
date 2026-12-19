<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanFolder;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\DocScan\Models\DocScanShare;
use App\Modules\DocScan\Models\DocScanSignature;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Everything that happens to a scan between the shutter and the library.
 *
 * The service owns three things the models cannot: the counters on the document row
 * (`page_count`, `size_bytes`, `thumb_path` are denormalised so a list of two hundred
 * scans does not stat two hundred files), the quota ceilings, and the rule that a page's
 * original bytes are immutable.
 *
 * Rendering a page is deliberately re-runnable from the original every time. `applyTo()`
 * takes the stored geometry, warps the untouched photo again and replaces only the
 * processed file, which is why changing a crop after five filters still looks sharp — no
 * edit is ever applied to another edit's output.
 */
class DocScanService
{
    public function __construct(
        private readonly DocScanStorage $storage,
        private readonly ScanEnhancer $enhancer,
        private readonly DocScanQuotas $quotas,
        private readonly DocScanTextService $text,
    ) {}

    /**
     * A fresh document. Created empty on purpose: the capture flow makes the row before
     * the first photo exists so the client has somewhere to upload page one.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(User $user, array $input): DocScanDocument
    {
        $this->guardDocuments($user);

        $folder = isset($input['folder_id']) && $input['folder_id']
            ? DocScanFolder::query()->for($user)->findOrFail($input['folder_id'])
            : null;

        $type = in_array($input['doc_type'] ?? '', DocScanDocument::TYPES, true)
            ? (string) $input['doc_type']
            : DocScanDocument::TYPE_OTHER;

        $source = in_array($input['source'] ?? '', DocScanDocument::SOURCES, true)
            ? (string) $input['source']
            : DocScanDocument::SOURCE_SCAN;

        $title = trim((string) ($input['title'] ?? ''));

        return DocScanDocument::create([
            'number' => $this->number(),
            'user_id' => $user->id,
            'folder_id' => $folder?->id,
            'title' => Str::limit($title !== '' ? $title : $this->suggestedTitle($type), 180),
            'doc_type' => $type,
            'status' => DocScanDocument::STATUS_DRAFT,
            'source' => $source,
            'tags' => $this->tags($input['tags'] ?? null),
            'ocr_lang' => $this->ocrLang($input['ocr_lang'] ?? null),
            'expires_at' => $this->expiry($input['keep_days'] ?? null),
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : null,
        ]);
    }

    /**
     * Store a capture.
     *
     * When the client already warped and filtered the photo it sends those bytes too, and
     * the server stores them without re-rendering: the phone saw the page live and its
     * result is the one the member agreed to. The original is kept either way, because a
     * re-crop later is worth more than the megabytes it costs.
     *
     * @param  array{quad?: list<mixed>, rotation?: int, filter?: string, enhance?: array<string, mixed>, auto_crop?: bool, processed?: string|null}  $input
     */
    public function addPage(DocScanDocument $document, UploadedFile $file, array $input = []): DocScanPage
    {
        $this->guardPageCount($document);

        $position = (int) $document->pages()->max('position') + 1;
        $userId = (int) $document->user_id;
        $documentId = (int) $document->id;

        $originalBytes = (string) $file->get();
        $originalPath = $this->storage->putUpload($file, $userId, $documentId, $position, DocScanStorage::KIND_ORIGINAL);
        [$ow, $oh] = $this->dimensions($originalBytes, $file->getClientMimeType());

        $quad = is_array($input['quad'] ?? null) && count($input['quad']) === 4
            ? $input['quad']
            : (($input['auto_crop'] ?? true) ? $this->enhancer->detectQuad($originalBytes) : null);

        $filter = $this->filter($input['filter'] ?? null, $document);
        $rotation = $this->rotation($input['rotation'] ?? 0);
        $enhance = is_array($input['enhance'] ?? null) ? $input['enhance'] : [];

        $page = DocScanPage::create([
            'document_id' => $documentId,
            'position' => $position,
            'original_path' => $originalPath,
            'original_mime' => $file->getClientMimeType() ?: 'image/jpeg',
            'original_bytes' => strlen($originalBytes),
            'original_width' => $ow,
            'original_height' => $oh,
            'rotation' => $rotation,
            'filter' => $filter,
            'crop' => $quad === null ? null : ['quad' => $this->points($quad, $ow, $oh)],
            'enhance' => $enhance === [] ? null : $enhance,
        ]);

        $clientBytes = isset($input['processed']) && is_string($input['processed']) ? $input['processed'] : null;

        if ($clientBytes !== null && $clientBytes !== '') {
            $this->storeClientRender($page, $clientBytes);
        } else {
            $this->render($page);
        }

        $this->syncCounts($document, $document->pages()->count() === 1);

        return $page->fresh();
    }

    /**
     * Accept pixels the member already agreed to on their screen.
     */
    public function storeClientRender(DocScanPage $page, string $bytes): void
    {
        $path = $this->storage->put(
            $bytes,
            (int) $page->document->user_id,
            (int) $page->document_id,
            DocScanStorage::KIND_PROCESSED.'-'.$page->position,
            'jpg',
        );

        [$width, $height] = $this->dimensions($bytes, 'image/jpeg');

        $page->forceFill([
            'processed_path' => $path,
            'processed_mime' => 'image/jpeg',
            'processed_bytes' => strlen($bytes),
            'width' => $width,
            'height' => $height,
        ])->save();
    }

    /**
     * Rebuild one page's processed file from its stored decisions.
     *
     * @param  array<string, mixed>|null  $changes
     */
    public function updatePage(DocScanPage $page, array $changes = []): DocScanPage
    {
        $dirty = [];

        if (array_key_exists('quad', $changes)) {
            $quad = is_array($changes['quad']) && count($changes['quad']) === 4
                ? $this->points($changes['quad'], (int) $page->original_width, (int) $page->original_height)
                : null;

            $dirty['crop'] = $quad === null ? null : ['quad' => $quad];
        }

        if (array_key_exists('enhance', $changes)) {
            $enhance = is_array($changes['enhance']) ? $changes['enhance'] : [];
            $dirty['enhance'] = $enhance === [] ? null : $enhance;
        }

        if (array_key_exists('filter', $changes)) {
            $dirty['filter'] = $this->filter($changes['filter'], $page->document);
        }

        if (array_key_exists('rotation', $changes)) {
            $dirty['rotation'] = $this->rotation($changes['rotation']);
        }

        if (array_key_exists('signature_id', $changes)) {
            $id = (int) $changes['signature_id'];
            $owned = $id > 0 && DocScanSignature::query()
                ->for($page->document->owner)
                ->whereKey($id)
                ->exists();

            $dirty['signature_id'] = $owned ? $id : null;
        }

        if (array_key_exists('watermark', $changes) || array_key_exists('watermark_tile', $changes)) {
            $previous = (array) $page->watermark;
            $incoming = array_key_exists('watermark', $changes) && is_array($changes['watermark'])
                ? $changes['watermark']
                : $previous;
            $text = Str::limit(trim((string) ($incoming['text'] ?? '')), 60, '');
            // The tile belongs to the words that were drawn into it, so a watermark map
            // arriving on its own replaces the tile rather than keeping a stale one that
            // spells the previous phrase. Only a request that says nothing about the
            // watermark leaves the stored tile in place.
            $tile = match (true) {
                array_key_exists('watermark_tile', $changes) => $this->storeTile($page, $changes['watermark_tile']),
                array_key_exists('watermark', $changes) => null,
                default => isset($previous['tile']) ? (string) $previous['tile'] : null,
            };

            $dirty['watermark'] = $text === '' && $tile === null ? null : [
                'text' => $text,
                'tile' => $tile,
                'opacity' => round(min(1.0, max(0.05, (float) ($incoming['opacity'] ?? 0.18))), 3),
                'spacing' => max(120, min(900, (int) ($incoming['spacing'] ?? 320))),
                'angle' => max(-90, min(90, (int) ($incoming['angle'] ?? -30))),
            ];

            $before = isset($previous['tile']) ? (string) $previous['tile'] : null;

            if ($before !== null && $before !== $tile) {
                $this->storage->delete($before);
            }
        }

        if (array_key_exists('annotations', $changes)) {
            $marks = array_values(array_filter((array) $changes['annotations'], 'is_array'));
            $ceiling = max(1, (int) config('atutu.docscan.max_annotations_per_page', 60));
            $dirty['annotations'] = $marks === [] ? null : array_map(
                fn (array $mark): array => $this->annotation($mark),
                array_slice($marks, 0, $ceiling),
            );
        }

        if ($dirty !== []) {
            $page->forceFill($dirty)->save();

            // The editor draws ink, highlights and Burmese labels with its own text engine, so
            // the pixels it hands back are the ones the member agreed to. Re-rendering from the
            // original would drop every mark on the page.
            $baked = isset($changes['rendered']) && is_string($changes['rendered']) && $changes['rendered'] !== '';

            if ($baked) {
                $this->storeClientRender($page, $changes['rendered']);
            } else {
                $this->render($page);
            }

            $this->syncCounts($page->document, (int) $page->position === 1);
        }

        return $page->fresh();
    }

    /**
     * One mark on a page, kept in the page's own 0..1 space.
     *
     * Fractions rather than pixels, because the member will re-crop and rotate the page after
     * drawing on it, and a highlight that slides off the clause it was drawn on is worse than
     * no highlight.
     *
     * @param  array<string, mixed>  $mark
     * @return array<string, mixed>
     */
    private function annotation(array $mark): array
    {
        $kind = in_array($mark['kind'] ?? '', DocScanPage::ANNOTATION_KINDS, true)
            ? (string) $mark['kind']
            : DocScanPage::ANNOTATION_INK;

        $points = [];

        foreach ((array) ($mark['points'] ?? []) as $point) {
            if (count($points) >= 64) {
                break;
            }

            $xy = ScanEnhancer::point($point);
            $points[] = ['x' => round(min(1.0, max(0.0, (float) $xy['x'])), 4), 'y' => round(min(1.0, max(0.0, (float) $xy['y'])), 4)];
        }

        $xy = ScanEnhancer::point($mark['at'] ?? null);

        return [
            'kind' => $kind,
            'points' => $points,
            'at' => ['x' => round(min(1.0, max(0.0, (float) $xy['x'])), 4), 'y' => round(min(1.0, max(0.0, (float) $xy['y'])), 4)],
            'text' => Str::limit(trim((string) ($mark['text'] ?? '')), 200, ''),
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($mark['color'] ?? '')) ? (string) $mark['color'] : '#111827',
            'width' => max(1, min(60, (int) ($mark['width'] ?? 6))),
            'signature_id' => isset($mark['signature_id']) && (int) $mark['signature_id'] > 0 ? (int) $mark['signature_id'] : null,
        ];
    }

    /**
     * The server-side pipeline: warp the untouched photo, then stamp and watermark.
     */
    public function render(DocScanPage $page): bool
    {
        $bytes = $this->storage->get($page->original_path);

        if ($bytes === null) {
            return false;
        }

        $result = $this->enhancer->process(
            $bytes,
            $page->quad(),
            $page->normalizedRotation(),
            (string) $page->filter,
            (array) $page->enhance,
        );

        if ($result === null) {
            return false;
        }

        $rendered = $result['bytes'];

        if ($page->signature_id && ($signature = DocScanSignature::find($page->signature_id))) {
            $ink = $this->storage->get($signature->path);

            if ($ink !== null) {
                $stamped = $this->enhancer->stamp($rendered, $ink, $this->signatureSpot($page));

                if ($stamped !== null) {
                    $rendered = $stamped;
                }
            }
        }

        // A free member always carries the deterrent stamp; a premium member's page is
        // only marked if they asked for their own watermark. That is the whole shape of
        // the "watermark-free export" line in the feature list.
        $premium = $this->quotas->isPremium($page->document->owner);
        $watermark = (array) $page->watermark;
        $asked = $watermark !== []
            && (filled($watermark['text'] ?? null) || filled($watermark['tile'] ?? null));

        if (! $premium || $asked) {
            if ($premium) {
                // The member's own tile wins because it carries the script this server cannot
                // shape. A dead path is never replaced with Atutu's mark: a paid member's
                // page must not leave the building wearing the free tier's branding.
                $tile = filled($watermark['tile'] ?? null)
                    ? $this->storage->get((string) $watermark['tile'])
                    : null;

                if ($tile === null && filled($watermark['text'] ?? null)) {
                    $tile = $this->watermarkTile($watermark);
                }
            } else {
                $tile = $this->watermarkTile([
                    'text' => 'ATUTU',
                    'spacing' => $watermark['spacing'] ?? 320,
                    'opacity' => $watermark['opacity'] ?? 0.25,
                ]);
            }

            if ($tile !== null) {
                $tiled = $this->enhancer->watermark($rendered, $tile, $watermark);

                if ($tiled !== null) {
                    $rendered = $tiled;
                }
            }
        }

        $previous = $page->processed_path;
        $path = $this->storage->put(
            $rendered,
            (int) $page->document->user_id,
            (int) $page->document_id,
            DocScanStorage::KIND_PROCESSED.'-'.$page->position,
            'jpg',
        );

        $page->forceFill([
            'processed_path' => $path,
            'processed_mime' => $result['mime'],
            'processed_bytes' => strlen($rendered),
            'width' => $result['width'],
            'height' => $result['height'],
        ])->save();

        if ($previous && $previous !== $path) {
            $this->storage->delete($previous);
        }

        return true;
    }

    /**
     * Move a page, which is the one operation that rewrites every neighbour's position.
     *
     * @param  list<int>  $pageIds
     */
    public function reorder(DocScanDocument $document, array $pageIds): void
    {
        $owned = $document->pages()->pluck('id')->all();
        $ordered = array_values(array_intersect(array_map('intval', $pageIds), $owned));

        // Anything the caller forgot is appended rather than dropped, so a client working
        // from a stale list cannot silently delete a page of someone's land deed.
        foreach ($owned as $id) {
            if (! in_array((int) $id, $ordered, true)) {
                $ordered[] = (int) $id;
            }
        }

        DB::transaction(function () use ($document, $ordered): void {
            // Two passes because the unique (document_id, position) index rejects a swap
            // made in place.
            foreach ($ordered as $index => $id) {
                DocScanPage::query()->whereKey($id)->update(['position' => -1000 - $index]);
            }

            foreach ($ordered as $index => $id) {
                DocScanPage::query()->whereKey($id)->update(['position' => $index + 1]);
            }
        });

        $this->syncCounts($document, true);
    }

    public function removePage(DocScanPage $page): void
    {
        $document = $page->document;

        $this->storage->delete($page->original_path);
        $this->storage->delete($page->processed_path);

        $watermark = (array) $page->watermark;

        if (filled($watermark['tile'] ?? null)) {
            $this->storage->delete((string) $watermark['tile']);
        }

        // The cover is page one, so removing page one invalidates it. Dropping the path
        // here makes syncCounts rebuild it instead of serving a deleted file.
        if ($page->original_path === $document->thumb_path || $page->processed_path === $document->thumb_path || (int) $page->position === 1) {
            $this->storage->delete((string) $document->thumb_path);
            $document->thumb_path = null;
        }

        $page->delete();

        $remaining = $document->pages()->orderBy('position')->get();

        foreach ($remaining as $index => $row) {
            $row->forceFill(['position' => $index + 1])->save();
        }

        $this->syncCounts($document, true);
    }

    /**
     * Delete a document and every byte it owns.
     */
    public function destroy(DocScanDocument $document): void
    {
        $this->storage->forgetDocument((int) $document->user_id, (int) $document->id);
        $document->pages()->delete();
        $document->delete();
    }

    /**
     * Recompute the denormalised columns and pick the cover image.
     *
     * The cover is rebuilt only when asked for, because a list of two hundred scans reads
     * `thumb_path` constantly and re-jpeg-ing page one on every title edit is pure cost.
     */
    public function syncCounts(DocScanDocument $document, bool $refreshThumb = false): void
    {
        $userId = (int) $document->user_id;
        $documentId = (int) $document->id;
        $pages = $document->pages()->get();

        $thumb = $pages->sortBy('position')->first();
        $path = $thumb?->processed_path ?: $thumb?->original_path;

        // The cover is a copy rather than a pointer: a viewer listing fifty documents
        // should not be opening each page file to find out what it looks like.
        if ($path !== null && ($refreshThumb || blank($document->thumb_path))) {
            $bytes = $this->storage->get($path);

            if ($bytes !== null) {
                $small = $this->enhancer->thumbnail($bytes, 420);
                $cover = $small['bytes'] ?? $bytes;
                $new = $this->storage->put(
                    $cover,
                    $userId,
                    $documentId,
                    DocScanStorage::KIND_THUMB.'-1',
                    'jpg',
                );

                // The cover keeps one path per document, so the rebuild usually overwrites it.
                // Deleting first would erase the bytes that were just written.
                if ($document->thumb_path
                    && $document->thumb_path !== $new
                    && str_contains((string) $document->thumb_path, '/'.DocScanStorage::KIND_THUMB.'-')) {
                    $this->storage->delete($document->thumb_path);
                }

                $document->thumb_path = $new;
            }
        }

        $document->forceFill([
            'page_count' => $pages->count(),
            'size_bytes' => (int) $pages->sum(fn (DocScanPage $page): int => $page->displayBytes()),
            'thumb_path' => $document->thumb_path,
            'status' => $pages->isEmpty() ? DocScanDocument::STATUS_DRAFT : DocScanDocument::STATUS_READY,
        ])->save();
    }

    /**
     * A stored quad in the original's pixel space, whatever units the client drew in.
     *
     * @param  list<mixed>  $quad
     * @return list<array{x: float, y: float}>
     */
    public function points(array $quad, int $width, int $height): array
    {
        $points = array_map([ScanEnhancer::class, 'point'], array_values($quad));
        $fractions = true;

        foreach ($points as $point) {
            if ($point['x'] > 1.5 || $point['y'] > 1.5) {
                $fractions = false;

                break;
            }
        }

        return array_map(static fn (array $p): array => [
            'x' => round(min(1.0, max(0.0, $fractions ? $p['x'] : $p['x'] / max(1, $width))) * $width, 2),
            'y' => round(min(1.0, max(0.0, $fractions ? $p['y'] : $p['y'] / max(1, $height))) * $height, 2),
        ], $points);
    }

    /* ---------------------------------------------------------------- signatures */

    public function saveSignature(User $user, ?UploadedFile $file, array $input): DocScanSignature
    {
        $name = Str::limit(trim((string) ($input['name'] ?? '')) ?: 'My signature', 80);
        $from = in_array($input['created_from'] ?? '', DocScanSignature::SOURCES, true)
            ? (string) $input['created_from']
            : DocScanSignature::FROM_PAD;

        if ($file === null) {
            throw ValidationException::withMessages([
                'signature' => 'Draw or choose a signature image first.',
            ]);
        }

        $bytes = (string) $file->get();
        $mime = (string) ($file->getClientMimeType() ?: 'image/png');
        [$width, $height] = $this->dimensions($bytes, $mime);
        $stem = 'signature-'.Str::lower(Str::random(10));
        // A plate drawn on the pad is PNG; one photographed off paper is JPEG. Naming a
        // JPEG `signature.png` would survive the render door, which reads the row, but not
        // a member who saves the file and opens it in another app.
        $path = $this->storage->put($bytes, (int) $user->id, 0, $stem, $this->storage->extension($mime));

        $signature = DocScanSignature::create([
            'user_id' => $user->id,
            'name' => $name,
            'path' => $path,
            'mime' => $file->getClientMimeType() ?: 'image/png',
            'bytes' => strlen($bytes),
            'width' => $width,
            'height' => $height,
            'ink_color' => (string) ($input['ink_color'] ?? '#10161F'),
            'created_from' => $from,
            'is_default' => $from === DocScanSignature::FROM_PAD && ! DocScanSignature::query()->where('user_id', $user->id)->exists(),
        ]);

        return $signature;
    }

    public function deleteSignature(DocScanSignature $signature): void
    {
        $this->storage->delete($signature->path);
        DocScanPage::query()->where('signature_id', $signature->id)->update(['signature_id' => null]);
        $signature->delete();
    }

    /* ------------------------------------------------------------------ passcode */

    public function setPasscode(DocScanDocument $document, string $code): DocScanDocument
    {
        if (! $this->quotas->limits($document->owner)['passcode']) {
            throw ValidationException::withMessages([
                'passcode' => 'Passcode protection is part of the premium scanner.',
            ]);
        }

        $clean = preg_replace('/\D/', '', $code) ?? '';
        $length = (int) config('atutu.docscan.passcode.length', 6);

        if (strlen($clean) < $length) {
            throw ValidationException::withMessages([
                'passcode' => 'Use at least '.$length.' digits.',
            ]);
        }

        $document->forceFill([
            'is_locked' => true,
            'passcode_hash' => Hash::make($clean),
            'passcode_set_at' => now(),
            'passcode_attempts' => 0,
            'passcode_locked_until' => null,
        ])->save();

        return $document;
    }

    public function clearPasscode(DocScanDocument $document): DocScanDocument
    {
        $document->forceFill([
            'is_locked' => false,
            'passcode_hash' => null,
            'passcode_set_at' => null,
            'passcode_attempts' => 0,
            'passcode_locked_until' => null,
        ])->save();

        return $document;
    }

    /**
     * Counted, cooled down, and hashed with the same driver as a login.
     */
    public function verifyPasscode(DocScanDocument $document, ?string $code): bool
    {
        if (! $document->hasPasscode()) {
            return true;
        }

        if ($document->passcodeCooling()) {
            throw ValidationException::withMessages([
                'passcode' => 'Too many tries. Wait a few minutes and try again.',
            ]);
        }

        if ($document->hasPasscode() && Hash::check(preg_replace('/\D/', '', (string) $code) ?? '', (string) $document->passcode_hash)) {
            $document->forceFill(['passcode_attempts' => 0, 'passcode_locked_until' => null])->save();

            return true;
        }

        $attempts = (int) $document->passcode_attempts + 1;
        $max = (int) config('atutu.docscan.passcode.max_attempts', 5);

        $document->forceFill([
            'passcode_attempts' => $attempts,
            'passcode_locked_until' => $attempts >= $max
                ? now()->addMinutes((int) config('atutu.docscan.passcode.lockout_minutes', 10))
                : $document->passcode_locked_until,
        ])->save();

        return false;
    }

    /* -------------------------------------------------------------------- quota */

    /**
     * What this member's library is actually using, in the units the ceilings are counted in.
     *
     * `storage_bytes` is every page on the disk, not just the renders: the untouched photo is
     * the bigger half of what a scanner costs a server, and a ceiling that ignored it would be
     * a number nobody pays for.
     *
     * @return array{documents: int, pages: int, storage_bytes: int, ocr_today: int, links: int, collaborators: int}
     */
    public function usage(User $user): array
    {
        $documents = DocScanDocument::query()->for($user)->pluck('id');

        return [
            'documents' => DocScanDocument::query()
                ->for($user)
                ->where('status', '!=', DocScanDocument::STATUS_ARCHIVED)
                ->count(),
            'pages' => (int) DocScanPage::query()->whereIn('document_id', $documents)->count(),
            'storage_bytes' => (int) DocScanPage::query()
                ->whereIn('document_id', $documents)
                ->selectRaw('COALESCE(SUM(original_bytes), 0) + COALESCE(SUM(processed_bytes), 0) AS bytes')
                ->value('bytes'),
            'ocr_today' => $this->text->usedToday($user),
            'links' => (int) DocScanShare::query()->whereIn('document_id', $documents)->usable()->count(),
            'collaborators' => (int) DocScanReview::query()
                ->whereIn('document_id', $documents)
                ->where('state', '!=', DocScanReview::STATE_DECLINED)
                ->count(),
        ];
    }

    private function guardDocuments(User $user): void
    {
        $ceiling = $this->quotas->limits($user)['documents'];

        if ($ceiling > 0 && DocScanDocument::query()->for($user)->where('status', '!=', DocScanDocument::STATUS_ARCHIVED)->count() >= $ceiling) {
            throw ValidationException::withMessages([
                'document' => 'Your library holds '.$ceiling.' '.$this->quotas->ceilingName('documents').'. Archive one, or upgrade for more.',
            ]);
        }
    }

    private function guardPageCount(DocScanDocument $document): void
    {
        $limits = $this->quotas->limits($document->owner);
        $perDocument = (int) ($limits['pages_per_document'] ?: config('atutu.docscan.max_pages', 20));

        if ($document->pages()->count() >= $perDocument) {
            throw ValidationException::withMessages([
                'page' => 'One document holds up to '.$perDocument.' pages.',
            ]);
        }

        $mb = (int) ($limits['storage_mb'] ?: $this->storageMb());
        $ceiling = $mb * 1048576;

        if ($ceiling > 0 && $document->processedBytes() >= $ceiling) {
            throw ValidationException::withMessages([
                'page' => 'This document has reached its '.$mb.' MB size limit.',
            ]);
        }

        // The library ceiling is a second, smaller door. Without it a member could hold the
        // whole allowance inside one document and keep adding pages anywhere else.
        if ($ceiling > 0 && $this->usage($document->owner)['storage_bytes'] >= $ceiling) {
            throw ValidationException::withMessages([
                'page' => 'Your scanner storage is full at '.$mb.' MB. Delete a scan, or upgrade for more.',
            ]);
        }
    }

    private function storageMb(): int
    {
        return max(1, (int) config('atutu.docscan.free.storage_mb', 200));
    }

    /* -------------------------------------------------------------------- helpers */

    /**
     * Where the signature sits, read back from the annotation the member dropped.
     *
     * Placement lives in the annotations list rather than a column because a signature is
     * one more thing drawn on the page, and the client that positioned it should not have
     * to send a second, different description of the same gesture.
     *
     * @return array{x: float, y: float, w: float}
     */
    private function signatureSpot(DocScanPage $page): array
    {
        $spot = ['x' => 0.55, 'y' => 0.72, 'w' => 0.4];

        foreach ((array) $page->annotations as $shape) {
            if (! is_array($shape) || ($shape['kind'] ?? '') !== DocScanPage::ANNOTATION_SIGNATURE) {
                continue;
            }

            $rect = is_array($shape['rect'] ?? null) ? $shape['rect'] : $shape;

            $spot = [
                'x' => min(1.0, max(0.0, (float) ($rect['x'] ?? $spot['x']))),
                'y' => min(1.0, max(0.0, (float) ($rect['y'] ?? $spot['y']))),
                'w' => min(1.0, max(0.05, (float) ($rect['w'] ?? $rect['width'] ?? $spot['w']))),
            ];
        }

        return $spot;
    }

    private function number(): string
    {
        do {
            $number = 'DSN-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (DocScanDocument::query()->where('number', $number)->exists());

        return $number;
    }

    private function suggestedTitle(string $type): string
    {
        return Str::title(str_replace('_', ' ', $type)).' '.now()->format('j M');
    }

    private function filter(mixed $filter, ?DocScanDocument $document): string
    {
        $value = (string) $filter;

        return in_array($value, DocScanPage::FILTERS, true) ? $value : ($document?->defaultFilter() ?? DocScanPage::FILTER_MAGIC);
    }

    private function rotation(mixed $degrees): int
    {
        $value = ((int) $degrees) % 360;

        return in_array($value, DocScanPage::ROTATIONS, true) ? $value : 0;
    }

    private function ocrLang(mixed $lang): string
    {
        $value = strtolower(trim((string) $lang));
        $allowed = OcrService::languageKeys();

        return in_array($value, $allowed, true) ? $value : (string) config('atutu.docscan.ocr_lang', 'my+en');
    }

    /**
     * @param  mixed  $tags
     * @return list<string>|null
     */
    private function tags(mixed $tags): ?array
    {
        if (! is_array($tags)) {
            return null;
        }

        $clean = [];

        foreach ($tags as $tag) {
            $value = Str::limit(trim((string) $tag), 40, '');

            if ($value !== '' && ! in_array($value, $clean, true)) {
                $clean[] = $value;
            }

            if (count($clean) >= 12) {
                break;
            }
        }

        return $clean === [] ? null : $clean;
    }

    private function expiry(mixed $days): ?\Illuminate\Support\Carbon
    {
        $value = (int) $days;

        return $value > 0 ? now()->addDays(min(3650, $value)) : null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensions(string $bytes, ?string $mime): array
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return [0, 0];
        }

        $size = [imagesx($image), imagesy($image)];
        imagedestroy($image);

        return $size;
    }

    /**
     * Keep the tile a member's phone drew, or nothing at all.
     *
     * GD's bitmap font has no Myanmar shaping, so a Burmese watermark can only be drawn where
     * the text engine lives. The bytes are accepted only if they decode as an image and stay
     * inside a tile's sensible bounds — a 12-megapixel "tile" is an upload attack wearing a
     * watermark's clothes, and the page it would be stamped on is smaller than it.
     *
     * @param  string|array<string, mixed>|null  $tile
     */
    private function storeTile(DocScanPage $page, mixed $tile): ?string
    {
        if (is_array($tile)) {
            $tile = $tile['bytes'] ?? null;
        }

        if (! is_string($tile) || $tile === '' || strlen($tile) > 2 * 1024 * 1024) {
            return null;
        }

        [$width, $height] = $this->dimensions($tile, 'image/png');

        if ($width < 8 || $height < 8 || $width > 1600 || $height > 1600) {
            return null;
        }

        return $this->storage->put(
            $tile,
            (int) $page->document->user_id,
            (int) $page->document_id,
            'watermark-'.$page->position,
            'png',
        );
    }

    /**
     * A diagonal "ATUTU" tile for a free member's export, drawn by GD so no font file
     * is needed — the free tier's watermark is a deterrent, not a typographic statement.
     *
     * @param  array<string, mixed>  $watermark
     */
    private function watermarkTile(array $watermark): ?string
    {
        $text = Str::limit(trim((string) ($watermark['text'] ?? 'ATUTU')), 24, '') ?: 'ATUTU';
        $width = max(120, (int) round(strlen($text) * 11));
        $image = imagecreatetruecolor($width, 40);

        if ($image === false) {
            return null;
        }

        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        // The glyph is drawn opaque on purpose: `ScanEnhancer::watermark()` fades the tile
        // by the member's own `opacity`, so a half-transparent tile here would be faded
        // twice and come out invisible.
        imagestring($image, 5, 4, 12, $text, imagecolorallocate($image, 120, 120, 130));

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
