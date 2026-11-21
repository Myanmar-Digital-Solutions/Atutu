<?php

namespace App\Modules\Dictionary\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DictionaryImageStorage
{
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * Decode an EngMyanDictionary picture data URI into the dictionary disk.
     *
     * @return array{path: string, mime: string}|null
     */
    public function storeDataUri(string $dataUri): ?array
    {
        if (! preg_match('~^data:(image/[a-z0-9.+-]+);base64,(.*)$~is', trim($dataUri), $matches)) {
            return null;
        }

        $mime = strtolower($matches[1]);
        $extension = self::EXTENSIONS[$mime] ?? null;

        if ($extension === null) {
            return null;
        }

        $binary = base64_decode(preg_replace('/\s+/', '', $matches[2]) ?? '', true);

        if ($binary === false || $binary === '') {
            return null;
        }

        if (strlen($binary) > (int) config('atutu.dictionary.image_max_bytes', 4194304)) {
            return null;
        }

        $path = 'dictionary/images/'.sha1($binary).'.'.$extension;

        if (! $this->disk()->exists($path)) {
            $this->disk()->put($path, $binary);
        }

        return ['path' => $path, 'mime' => $mime];
    }

    public function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        $diskName = $this->diskName();

        if (! Storage::disk($diskName)->exists($path)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.dictionary.image_url_ttl', 21600));

            return Storage::disk($diskName)->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable $exception) {
            Log::warning('Dictionary image URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function delete(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        $this->disk()->delete(ltrim($path, '/'));
    }

    public function diskName(): string
    {
        return (string) config('atutu.dictionary.image_disk', 'local');
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
