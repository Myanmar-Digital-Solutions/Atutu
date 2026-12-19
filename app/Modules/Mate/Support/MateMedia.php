<?php

namespace App\Modules\Mate\Support;

use App\Modules\Shared\Uploads\MediaScanService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Where Mate's own files live and how long a link to them is good for.
 *
 * Mate stores three kinds of material: a voice intro, a voice note on a post, and a room
 * cover. All of them are private-by-default social content, so nothing here is a public
 * disk path — every read goes through a signed URL with a short life, which is also what
 * lets a deleted post stop being fetchable without a disk sweep.
 *
 * The prefix is the member id, not the kind, so "delete this person's Mate data" is one
 * folder removal instead of a query across three columns.
 */
final class MateMedia
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    private const AUDIO_EXTENSIONS = ['webm', 'ogg', 'opus', 'm4a', 'mp3', 'wav'];

    public static function diskName(): string
    {
        return (string) config('atutu.mate.disk', 'local');
    }

    public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(self::diskName());
    }

    public static function urlTtl(): int
    {
        return max(60, (int) config('atutu.mate.url_ttl', 900));
    }

    /**
     * @return string|null the stored path, or null when the file was rejected
     */
    public static function putImage(UploadedFile $file, int $userId): ?string
    {
        return self::put($file, $userId, self::IMAGE_EXTENSIONS, 'img');
    }

    public static function putAudio(UploadedFile $file, int $userId): ?string
    {
        return self::put($file, $userId, self::AUDIO_EXTENSIONS, 'voice');
    }

    private static function put(UploadedFile $file, int $userId, array $allowed, string $kind): ?string
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        if ($extension === '' || ! in_array($extension, $allowed, true)) {
            $extension = $kind === 'voice' ? 'webm' : 'jpg';
        }

        $path = 'mate/'.$userId.'/'.$kind.'/'.Str::uuid()->toString().'.'.$extension;
        $disk = self::disk();

        if (! $disk->putFileAs(dirname($path), $file, basename($path))) {
            return null;
        }

        self::queueScan($path);

        return $path;
    }

    /**
     * The same guard as the `ScansMedia` trait, restated because every door here is static and
     * the trait method needs an instance. The disabled default keeps this a config read.
     */
    private static function queueScan(string $path): void
    {
        if (! (bool) config('atutu.uploads.scan.enabled', false)) {
            return;
        }

        app(MediaScanService::class)->queueScan(self::diskName(), $path);
    }

    /**
     * A link a client can play, or null when there is no file to link to.
     */
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $disk = self::disk();

        if (method_exists($disk, 'temporaryUrl')) {
            try {
                return $disk->temporaryUrl($path, now()->addSeconds(self::urlTtl()));
            } catch (\Throwable) {
                // A local driver cannot mint one; fall through to a platform-signed route.
            }
        }

        return URL::temporarySignedRoute(
            'mate.media',
            now()->addSeconds(self::urlTtl()),
            ['path' => $path],
        );
    }

    public static function delete(?string $path): void
    {
        if ($path !== null && $path !== '' && self::disk()->exists($path)) {
            self::disk()->delete($path);
        }
    }

    /**
     * The duration a client reported for a clip, clamped to what the vertical allows.
     */
    public static function clampSeconds(mixed $raw, int $max): int
    {
        return max(0, min($max, (int) round((float) $raw)));
    }
}
