<?php

namespace App\Modules\Settings\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Branding assets uploaded from the settings screens (logo, favicon, login
 * background) are public, so the stored path is handed back as a URL and the
 * settings row keeps that URL — the same shape the free-text field used to hold.
 */
class SettingImageStorage
{
    use ScansMedia;

    public const PREFIX = 'settings';

    public function store(UploadedFile $file, string $group, string $field): string
    {
        $disk = $this->diskName();
        $path = $file->store($this->directory($group, $field), $disk);

        $this->queueMediaScan($disk, $path);

        return Storage::disk($disk)->url($path);
    }

    /**
     * Removes a file this class stored. External URLs and anything outside the
     * settings prefix are left alone.
     */
    public function delete(?string $url): void
    {
        if ($url === null || trim($url) === '') {
            return;
        }

        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || ! str_contains($path, '/storage/')) {
            return;
        }

        $relative = ltrim(Str::after($path, '/storage/'), '/');

        if (! str_starts_with($relative, self::PREFIX.'/')) {
            return;
        }

        Storage::disk($this->diskName())->delete($relative);
    }

    public function directory(string $group, string $field): string
    {
        return self::PREFIX.'/'.$group.'/'.$field;
    }

    public function maxKb(): int
    {
        return max(256, (int) config('atutu.uploads.theme.max_kb', 5120));
    }

    public function diskName(): string
    {
        return (string) config('atutu.uploads.theme.disk', 'public');
    }
}
