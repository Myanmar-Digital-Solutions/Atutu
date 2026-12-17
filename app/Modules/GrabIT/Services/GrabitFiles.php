<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Where a member's copy lives, and how a path is never built from a name.
 *
 * Every stored object hangs under `{path}/{user_id}/{grab_id}…`: the id is the
 * only part of the address a filename can influence, and a filename is text a
 * remote site chose. Thumbnails get their own folder because they are metadata
 * about a paste rather than the copy itself, and they outlive the paste.
 *
 * Random access is the reason the engine works on a real file rather than through
 * Flysystem: a resume is an `fseek` to `bytes_done`, and a sliced file is written
 * at several offsets at once. On a local disk that file *is* the stored object;
 * on any other disk the same work happens in a scratch copy that is uploaded once
 * the last byte arrives.
 */
final class GrabitFiles
{
    public function diskName(): string
    {
        return (string) config('grabit.disk', 'local');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function isLocal(): bool
    {
        return ($this->diskName() === 'local' || (string) config("filesystems.disks.{$this->diskName()}.driver", 'local') === 'local')
            && method_exists($this->disk(), 'path');
    }

    public function root(): string
    {
        return trim((string) config('grabit.path', 'grabit'), '/');
    }

    /**
     * The folder one member's copies live under.
     */
    public function folder(int $userId): string
    {
        return $this->root().'/'.$userId;
    }

    public function finalPath(int $userId, int $grabId, string $filename): string
    {
        $safe = $this->safeName($filename);

        return $this->folder($userId).'/'.$grabId.'-'.$safe;
    }

    public function partPath(int $userId, int $grabId): string
    {
        return $this->folder($userId).'/'.$grabId.'.part';
    }

    public function thumbPath(int $userId, string $token): string
    {
        return $this->folder($userId).'/thumb-'.preg_replace('/[^a-z0-9]/i', '', $token);
    }

    /**
     * A real filesystem name for a title the site wrote.
     */
    public function safeName(string $filename): string
    {
        $name = str_replace(['/', '\\', '..'], '_', trim($filename));
        $name = (string) preg_replace('/[\x00-\x1f<>:"|?*]+/u', '_', $name);
        $name = trim($name, ' .');
        $name = Str::limit($name === '' ? 'download' : $name, 120, '');

        // A name Windows would refuse, or that would hide the extension.
        if (in_array(strtolower($name), ['con', 'prn', 'aux', 'nul', 'com1', 'lpt1'], true)) {
            $name = 'file-'.$name;
        }

        return $name;
    }

    /**
     * The absolute path the pump writes at. Local disks store in place; anything
     * else gets a scratch file under storage so the engine still resumes.
     */
    public function workPath(string $relative): string
    {
        if ($this->isLocal()) {
            $path = str_replace('/', DIRECTORY_SEPARATOR, $relative);

            return rtrim((string) $this->disk()->path(''), '/\\').DIRECTORY_SEPARATOR.$path;
        }

        return storage_path('app'.DIRECTORY_SEPARATOR.'grabit-scratch'.DIRECTORY_SEPARATOR
            .str_replace('/', DIRECTORY_SEPARATOR, ltrim($relative, '/')));
    }

    /**
     * Move a finished scratch file onto the disk. Local disks already hold it.
     */
    public function store(string $relative, string $absolute): bool
    {
        if ($this->isLocal()) {
            return is_file($absolute);
        }

        $handle = @fopen($absolute, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return $this->disk()->put($relative, (string) stream_get_contents($handle)) !== false;
        } finally {
            fclose($handle);
            @unlink($absolute);
        }
    }

    /**
     * @return resource|null
     */
    public function open(string $absolute, string $mode)
    {
        $dir = dirname($absolute);

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return null;
        }

        return @fopen($absolute, $mode);
    }

    public function exists(?string $relative): bool
    {
        return $relative !== null && $relative !== '' && $this->disk()->exists($relative);
    }

    public function size(?string $relative): int
    {
        if ($relative === null || $relative === '') {
            return 0;
        }

        if ($this->isLocal()) {
            $path = $this->workPath($relative);

            return is_file($path) ? (int) filesize($path) : 0;
        }

        return (int) ($this->disk()->size($relative) ?: 0);
    }

    public function delete(?string $relative): void
    {
        if ($relative === null || $relative === '') {
            return;
        }

        try {
            $this->disk()->delete($relative);
        } catch (\Throwable) {
            // A copy that cannot be deleted is a storage leak, not a failed
            // request: the sweep will try again and the member keeps their file.
        }

        if ($this->isLocal()) {
            $path = $this->workPath($relative);

            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * A content type for the download header. The extension the member sees wins
     * over a guess, because a .mp4 served as application/octet-stream is a file
     * their phone will not open.
     */
    public function mimeType(string $filename, string $fallback = 'application/octet-stream'): string
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return match ($extension) {
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'mkv' => 'video/x-matroska',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'opus' => 'audio/opus',
            'ogg' => 'audio/ogg',
            'wav' => 'audio/wav',
            'flac' => 'audio/flac',
            'pdf' => 'application/pdf',
            'epub' => 'application/epub+zip',
            'zip' => 'application/zip',
            'json' => 'application/json',
            'txt', 'csv', 'md' => 'text/plain',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => $fallback,
        };
    }
}
