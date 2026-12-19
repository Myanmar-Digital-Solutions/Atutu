<?php

namespace App\Modules\Cloud\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a locker file lives and how anybody reaches it.
 *
 * Layout is `cloud/{user}/{ulid}.{ext}`. The member id comes first so erasing an
 * account is one recursive remove rather than a walk of every file row, and the
 * generated name means a rename never touches the bytes — a name is a label on a row,
 * not a path a client can steer.
 *
 * Nothing here returns a public URL. The default disk is private, so a read either
 * gets a signed route or a streamed response that re-checks the owner, and the same
 * code moves to an object bucket by changing one config value.
 */
class CloudStorage
{
    use ScansMedia;

    public const KIND_ORIGINAL = 'file';

    public function diskName(): string
    {
        return (string) config('atutu.cloud.disk', 'local');
    }

    public function prefix(): string
    {
        return trim((string) config('atutu.cloud.prefix', 'cloud'), '/');
    }

    /**
     * Persist an upload and report what actually landed on the disk.
     *
     * The size and hash are read back from the stored file rather than taken from the
     * request, so the number the allowance is charged with is the number that exists.
     *
     * @return array{path: string, bytes: int, sha256: string, mime: string}
     */
    public function putUpload(UploadedFile $file, int $userId, string $extension = ''): array
    {
        $extension = $extension !== ''
            ? $extension
            : $this->extension($file->getClientOriginalExtension(), $file->getClientMimeType());

        $path = $this->disk()->putFileAs(
            $this->directory($userId),
            $file,
            basename($this->path($userId, $extension)),
        );

        if (! is_string($path)) {
            abort(500, 'The storage service refused the file.');
        }

        // The sniffed type describes the bytes; the browser's claim does not.
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

        return $this->report($path, $mime);
    }

    /**
     * Copy bytes the platform already holds into the locker.
     *
     * This is the "save it" path: a photo in a message, a scan, a recording. The
     * member asked for a copy that outlives the record it came from, so a new path is
     * written rather than pointing the locker row at the old one — if the message is
     * deleted, the saved copy is supposed to survive.
     *
     * @return array{path: string, bytes: int, sha256: string, mime: string}
     */
    public function copyFrom(string $sourceDisk, string $sourcePath, int $userId, ?string $mime = null): array
    {
        $from = Storage::disk($sourceDisk);

        if (! $from->exists($sourcePath)) {
            abort(404, 'That file is no longer on the server.');
        }

        $extension = $this->extension(pathinfo($sourcePath, PATHINFO_EXTENSION), $mime);
        $path = $this->path($userId, $extension);
        $stream = $from->readStream($sourcePath);

        if (! is_resource($stream) || $this->disk()->writeStream($path, $stream) === false) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            abort(500, 'The storage service refused the copy.');
        }

        fclose($stream);

        $storedMime = (string) ($mime ?: $from->mimeType($sourcePath) ?: 'application/octet-stream');

        return $this->report($path, $storedMime);
    }

    /**
     * Write bytes the platform produced (an export, a render) into the locker.
     *
     * @return array{path: string, bytes: int, sha256: string, mime: string}
     */
    public function putBytes(string $bytes, int $userId, string $extension, string $mime): array
    {
        $path = $this->path($userId, $extension);
        $this->disk()->put($path, $bytes);

        return $this->report($path, $mime);
    }

    public function path(int $userId, string $extension): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '');

        return $this->directory($userId).'/'.((string) Str::ulid()).($safe !== '' ? '.'.$safe : '');
    }

    public function directory(int $userId): string
    {
        return $this->prefix().'/'.$userId;
    }

    public function delete(?string $path): bool
    {
        if (blank($path)) {
            return false;
        }

        return $this->disk()->delete($path);
    }

    /**
     * What is actually on the disk for a path, or null when it is gone. A row whose
     * bytes vanished is told about rather than left as an apparent success.
     */
    public function size(?string $path): ?int
    {
        if (blank($path) || ! $this->disk()->exists($path)) {
            return null;
        }

        return (int) $this->disk()->size($path);
    }

    /**
     * The size of a file on some other disk, which is what a save-from-another-module
     * needs before it copies: refusing a 4 GB clip once it is already inside the locker
     * is not a refusal.
     */
    public function sizeOf(?string $disk, ?string $path): ?int
    {
        if (blank($disk) || blank($path)) {
            return null;
        }

        try {
            $source = Storage::disk((string) $disk);

            return $source->exists($path) ? (int) $source->size($path) : null;
        } catch (\Throwable $exception) {
            return null;
        }
    }

    public function read(string $path): string
    {
        return (string) $this->disk()->get($path);
    }

    public function absolutePath(string $path): string
    {
        return (string) $this->disk()->path($path);
    }

    /**
     * A short-lived signed URL, or null when the disk cannot mint one — in which case
     * the caller serves the file itself through the authorized endpoint.
     */
    public function url(?string $path, int $minutes = 0): ?string
    {
        if (blank($path) || ! $this->disk()->exists($path)) {
            return null;
        }

        $disk = $this->disk();

        try {
            if (method_exists($disk, 'temporaryUrl')) {
                return (string) $disk->temporaryUrl($path, now()->addMinutes(max(1, $minutes)));
            }
        } catch (\Throwable $exception) {
            return null;
        }

        // A local disk has no public URL to hand out — `/storage/...` is only reachable
        // when the disk was linked and public, which a locker deliberately is not. So a
        // signed URL is refused and the caller streams the file itself.
        return $disk->getConfig('driver') === 'local' ? null : (string) $disk->url($path);
    }

    /**
     * The file as a seekable response, so a video scrub does not re-download the clip.
     *
     * @param  array<string, string>  $headers
     */
    public function response(string $path, ?string $downloadName = null, array $headers = []): Response
    {
        $disk = $this->disk();

        abort_unless($disk->exists($path), 410, 'That file is no longer on the platform.');

        return $disk->response($path, $downloadName ?: basename($path), $headers);
    }

    /**
     * @return array{path: string, bytes: int, sha256: string, mime: string}
     */
    private function report(string $path, string $claimedMime): array
    {
        $this->queueMediaScan($this->diskName(), $path);

        $disk = $this->disk();
        $absolute = $disk->path($path);

        return [
            'path' => $path,
            'bytes' => max(0, (int) ($disk->exists($path) ? $disk->size($path) : 0)),
            'sha256' => is_file($absolute) ? (string) hash_file('sha256', $absolute) : '',
            'mime' => $claimedMime,
        ];
    }

    /**
     * A stored extension comes from the sniffed type when there is one. An unknown
     * type keeps the client's extension rather than inventing a container, because a
     * locker holds what the member had, not what the server can preview.
     */
    private function extension(string $nameExtension, ?string $mime): string
    {
        $fromMime = match (strtolower(trim((string) $mime))) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'audio/mpeg' => 'mp3',
            'audio/mp4', 'audio/aac' => 'm4a',
            'audio/ogg' => 'ogg',
            'audio/wav', 'audio/x-wav' => 'wav',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'text/csv' => 'csv',
            'application/zip', 'application/x-zip-compressed' => 'zip',
            default => '',
        };

        if ($fromMime !== '') {
            return $fromMime;
        }

        $clean = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $nameExtension) ?? '');

        return $clean === '' ? 'bin' : Str::limit($clean, 8, '');
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
