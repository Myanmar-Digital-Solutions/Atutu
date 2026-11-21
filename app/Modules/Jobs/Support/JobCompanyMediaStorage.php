<?php

namespace App\Modules\Jobs\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Company branding (logo and cover). These are public marketing images, like
 * shop logos, so they live on a public disk by default.
 */
class JobCompanyMediaStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, int $companyId, string $kind): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
        $name = Str::lower(Str::random(16)).'.'.$extension;
        $directory = 'job-companies/'.$companyId.'/'.($kind === 'cover' ? 'cover' : 'logo');

        $this->disk()->putFileAs($directory, $file, $name);

        $path = $directory.'/'.$name;

        $this->queueMediaScan($this->diskName(), $path);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($this->isRelative($path)) {
            $this->disk()->delete(ltrim((string) $path, '/'));
        }
    }

    public function url(?string $path): ?string
    {
        if (! $this->isRelative($path)) {
            return $path;
        }

        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        if ($this->diskName() === 'public') {
            return $disk->url($path);
        }

        try {
            $ttl = max(60, (int) config('atutu.jobs.companies.media_url_ttl', 21600));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    public function diskName(): string
    {
        return (string) config('atutu.jobs.companies.media_disk', 'public');
    }

    private function isRelative(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && ! Str::startsWith($path, ['http://', 'https://']);
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
