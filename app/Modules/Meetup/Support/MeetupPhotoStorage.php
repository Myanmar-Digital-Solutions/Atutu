<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Group covers and wall photos.
 *
 * A disk path goes in the row and a URL comes out of the payload, which is how every
 * other module on the platform stores a picture: it keeps the record readable when the
 * CDN host changes, and a hand-pasted https:// cover passes straight through untouched.
 */
class MeetupPhotoStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, string $folder): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = now()->format('YmdHis').'-'.Str::lower(Str::random(16)).'.'.$extension;
        $directory = 'meetup/'.trim($folder, '/');

        $this->disk()->putFileAs($directory, $file, $name);
        $path = $directory.'/'.$name;

        $this->queueMediaScan($this->diskName(), $path);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        $this->disk()->delete(ltrim($path, '/'));
    }

    public function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            return $disk->url($path);
        } catch (\Throwable $exception) {
            Log::warning('Meetup photo URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function diskName(): string
    {
        return (string) config('atutu.meetup.photo_disk', 'public');
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
