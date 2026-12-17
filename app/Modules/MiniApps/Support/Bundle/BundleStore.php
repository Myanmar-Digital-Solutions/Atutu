<?php

namespace App\Modules\MiniApps\Support\Bundle;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Turns a validated bundle folder into the artifact a phone downloads.
 *
 * The zip is written deterministically from the file list the validator already
 * accepted, so what gets hashed and signed is exactly what passed the rules — a second
 * sweep of the folder could pick up a file that was rejected a moment earlier.
 */
final class BundleStore
{
    public function __construct(private readonly string $disk = 'miniapps') {}

    public static function default(): self
    {
        return new self((string) config('atutu.platform.bundle_disk', 'miniapps'));
    }

    /**
     * The layout the phone is told to expect, one directory per release so retiring a
     * version removes its bytes without touching its neighbours.
     */
    public function pathFor(string $slug, string $version, string $channel): string
    {
        return sprintf('releases/%s/%s/%s/bundle.zip', $slug, $channel, $version);
    }

    /**
     * @param  list<string>  $files  relative paths, as returned by BundleValidator
     * @return array{path: string, bytes: int, sha256: string, files: int}
     */
    public function pack(string $directory, array $files, string $relativePath): array
    {
        $root = rtrim(str_replace('\\', '/', $directory), '/');
        $staging = tempnam(sys_get_temp_dir(), 'atutu-bundle-').'.zip';

        $zip = new ZipArchive;
        $opened = $zip->open($staging, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            throw new RuntimeException("ZipArchive could not create a staging bundle (code {$opened}).");
        }

        sort($files);

        foreach ($files as $relative) {
            $source = $root.'/'.$relative;

            if (is_file($source)) {
                $zip->addFile($source, $relative);
            }
        }

        $zip->close();

        $packed = [
            'path' => $relativePath,
            'bytes' => (int) (filesize($staging) ?: 0),
            'sha256' => (string) hash_file('sha256', $staging),
            'files' => count($files),
        ];

        $this->disk()->put($relativePath, (string) file_get_contents($staging));
        unlink($staging);

        return $packed;
    }

    public function exists(string $relativePath): bool
    {
        return $this->disk()->exists($relativePath);
    }

    /**
     * A short-lived, signed link. The phone is never handed a stable URL it could be
     * tricked into following, and the link dies before it is worth mirroring.
     */
    public function temporaryUrl(string $relativePath, ?int $ttl = null): ?string
    {
        $ttl = $ttl ?? (int) config('atutu.platform.bundle_url_ttl', 600);

        try {
            return $this->disk()->temporaryUrl($relativePath, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read one member of the archive without shipping the whole thing, which is how an
     * sdui spec can be served inline instead of making a phone download a zip to draw a
     * screen it will throw away.
     *
     * @return array<string, mixed>|null
     */
    public function entryJson(string $relativePath, string $entry): ?array
    {
        $absolute = $this->disk()->path($relativePath);

        if (! is_readable($absolute)) {
            return null;
        }

        $zip = new ZipArchive;

        if ($zip->open($absolute) !== true) {
            return null;
        }

        $raw = $zip->getFromName($entry);
        $zip->close();

        if (! is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function read(string $relativePath): string
    {
        return (string) $this->disk()->get($relativePath);
    }

    public function delete(string $relativePath): void
    {
        $this->disk()->delete($relativePath);
    }

    private function disk(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
