<?php

namespace App\Modules\DocScan\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where a scan lives on disk and how anybody gets to it.
 *
 * Layout is `docscan/{user}/{document}/{kind}-{page}.{ext}`. The member id is the first
 * segment rather than the document id so a bulk delete on account erasure is one
 * recursive remove instead of a walk of every document row, and so a misconfigured
 * public disk leaks a directory per person rather than a directory per paper.
 *
 * Originals and processed renders sit side by side on purpose: re-processing a page
 * replaces the processed file and leaves the photo untouched, which is the difference
 * between an editable scan and a one-shot filter.
 */
class DocScanStorage
{
    use ScansMedia;

    public const KIND_ORIGINAL = 'original';

    public const KIND_PROCESSED = 'processed';

    public const KIND_THUMB = 'thumb';

    public const KIND_SIGNATURE = 'signature';

    public const KIND_EXPORT = 'export';

    public function diskName(): string
    {
        return (string) config('atutu.docscan.disk', 'local');
    }

    /**
     * Persist an uploaded capture and return its stored path.
     */
    public function putUpload(UploadedFile $file, int $userId, int $documentId, int $position, string $kind): string
    {
        $extension = $this->extension($file->getClientMimeType() ?: $file->getClientOriginalExtension());

        return $this->put(
            (string) $file->get(),
            $userId,
            $documentId,
            $kind.'-'.$position,
            $extension,
        );
    }

    /**
     * @param  string  $bytes  the image itself, already read
     */
    public function put(string $bytes, int $userId, int $documentId, string $stem, string $extension): string
    {
        $path = $this->path($userId, $documentId, $stem, $extension);

        $this->disk()->put($path, $bytes);
        $this->queueMediaScan($this->diskName(), $path);

        return $path;
    }

    public function path(int $userId, int $documentId, string $stem, string $extension): string
    {
        $safe = Str::of($stem)->replaceMatches('/[^A-Za-z0-9._-]/', '_')->trim('._')->value();

        return 'docscan/'.$userId.'/'.$documentId.'/'.($safe !== '' ? $safe : 'page').'.'.ltrim($extension, '.');
    }

    public function get(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        $bytes = $this->disk()->get($path);

        return $bytes === null ? null : (string) $bytes;
    }

    /**
     * A local file path for the PDF assembler, which reads pages by handle rather than
     * pulling every byte into memory first.
     */
    public function localPath(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        $disk = $this->disk();

        if (method_exists($disk, 'path') && $disk->exists($path)) {
            return (string) $disk->path($path);
        }

        $bytes = $this->get($path);

        if ($bytes === null) {
            return null;
        }

        $temp = tempnam(sys_get_temp_dir(), 'atutu-scan-').'.jpg';
        file_put_contents($temp, $bytes);

        return $temp;
    }

    /**
     * Write a finished export and return its path.
     */
    public function putExport(string $bytes, int $userId, int $documentId, string $stem, string $extension): string
    {
        $path = $this->path($userId, $documentId, 'export-'.$stem, $extension);
        $this->disk()->put($path, $bytes);

        return $path;
    }

    public function delete(?string $path): void
    {
        if (blank($path)) {
            return;
        }

        $this->disk()->delete($path);
    }

    /**
     * Delete everything under a document's prefix, which is what a page re-process and
     * a document delete both need so orphaned rasters do not pile up on the disk.
     */
    public function forgetDocument(int $userId, int $documentId): void
    {
        $prefix = 'docscan/'.$userId.'/'.$documentId;
        $disk = $this->disk();

        foreach ($disk->allFiles($prefix) as $file) {
            $disk->delete($file);
        }
    }

    /**
     * A short-lived signed URL, or null when the disk cannot serve one.
     *
     * Private disks are the default for scans — these are people's identity documents —
     * so a client that wants an image gets a signed route rather than a public path, and
     * the same call works unchanged if a deployment moves to S3.
     */
    public function url(?string $path, int $minutes = 20): ?string
    {
        if (blank($path)) {
            return null;
        }

        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            return method_exists($disk, 'temporaryUrl')
                ? (string) $disk->temporaryUrl($path, now()->addMinutes(max(1, $minutes)))
                : (string) $disk->url($path);
        } catch (\Throwable $exception) {
            Log::warning('DocScan media URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The extension a sniffed mime should be stored under. Anything unexpected becomes
     * a JPEG, because the scanner's own output is JPEG and a foreign container that
     * survived upload validation is rarer than a client that mislabels its own file.
     */
    public function extension(?string $mimeOrExtension): string
    {
        $value = strtolower(trim((string) $mimeOrExtension));

        return match (true) {
            $value === 'image/png', $value === 'png' => 'png',
            $value === 'image/webp', $value === 'webp' => 'webp',
            $value === 'image/heic', $value === 'heic' => 'heic',
            $value === 'application/pdf', $value === 'pdf' => 'pdf',
            $value === 'application/zip', $value === 'zip' => 'zip',
            $value === 'text/plain', $value === 'txt' => 'txt',
            default => 'jpg',
        };
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
