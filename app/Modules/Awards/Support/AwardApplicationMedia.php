<?php

namespace App\Modules\Awards\Support;

use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shared\Uploads\UploadValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Storing the paperwork behind an award entry.
 *
 * Evidence goes to the private disk, never the public one. A nominee's licence, ID or
 * contract number is filed to convince a reviewer, and a guessable URL under /storage would
 * hand it to anybody who found the right filename. Reviews therefore read files back through
 * an authorising controller rather than a direct link.
 *
 * The checksum is kept so the same document cannot be filed twice under two different
 * entries, which is how one certificate ends up nominating three artists.
 */
final class AwardApplicationMedia
{
    use ScansMedia;

    public function __construct(private readonly UploadValidator $uploads) {}

    /**
     * @return array{path: string, checksum: string|null, size_kb: int, mime: string}
     */
    public function store(UploadedFile $file, int $applicationId): array
    {
        // Both the filing and the add-later route land here, so the allowlist is
        // asserted once, before anything touches the disk. The review screen serves
        // these bytes back inline, which is why an executable cannot be evidence.
        $this->uploads->validate(
            $file,
            'evidence',
            max(1, (int) config('atutu.awards.applications.evidence_max_kb', 8192)),
        );

        $disk = $this->disk();
        $realPath = $file->getRealPath();
        // A failed read leaves the checksum null rather than inventing one: a random value
        // would look like a working duplicate check while never matching anything.
        $checksum = $realPath === false ? null : (hash_file('sha256', $realPath) ?: null);
        $path = $file->store($this->folder($applicationId), $disk);

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                'documents' => ['That file could not be stored. Please try again.'],
            ]);
        }

        $this->queueMediaScan($disk, $path);

        // The sniffed type, not the browser's claim: this value becomes the
        // Content-Type when a reviewer opens the file.
        $mime = (string) $file->getMimeType();

        return [
            'path' => $path,
            'checksum' => $checksum,
            'size_kb' => max(1, (int) ceil((int) $file->getSize() / 1024)),
            'mime' => $mime !== '' ? $mime : (string) $file->getClientMimeType(),
        ];
    }

    public function delete(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        Storage::disk($this->disk())->delete($path);
    }

    public function exists(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && Storage::disk($this->disk())->exists($path);
    }

    public function absolutePath(?string $path): ?string
    {
        if (! $this->exists($path)) {
            return null;
        }

        return Storage::disk($this->disk())->path((string) $path);
    }

    /**
     * The bytes behind a piece of evidence, or null when it must not be opened.
     *
     * Quarantine lives here rather than in each reader because there is one way anybody
     * should reach a member's paperwork, and a second controller that forgot the check
     * would fail quietly: an infected upload rendered inline to the reviewer whose job is
     * to notice it. Callers still ask the document whether it was blocked — that is the
     * difference between "unavailable" and "held back", which a reviewer needs to know.
     */
    public function reviewPath(AwardApplicationDocument $document): ?string
    {
        return $document->isBlocked() ? null : $this->absolutePath($document->path);
    }

    public function disk(): string
    {
        return (string) config('atutu.awards.evidence_disk', 'local');
    }

    /**
     * Sharded by application so one season does not create a directory with a hundred
     * thousand files in it.
     */
    private function folder(int $applicationId): string
    {
        return 'awards/evidence/'.$applicationId;
    }
}
