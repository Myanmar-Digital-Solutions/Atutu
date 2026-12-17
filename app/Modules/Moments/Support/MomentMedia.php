<?php

namespace App\Modules\Moments\Support;

use App\Modules\Moments\Models\MomentMedia as MomentMediaModel;
use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MomentMedia
{
    use ScansMedia;

    public function store(UploadedFile $file, int $userId): string
    {
        $path = $file->store('moments/'.$userId, $this->disk());

        $this->queueMediaScan($this->disk(), $path);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        Storage::disk($this->disk())->delete($path);
    }

    public function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $disk = Storage::disk($this->disk());

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.moments.media_url_ttl', 21600));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * URL for a media row. Local disks stream through the authenticated
     * endpoint so every request is re-checked against moment visibility
     * (and never depends on temporaryUrl support); cloud disks keep using
     * time-limited signed URLs.
     */
    public function urlFor(MomentMediaModel $media): ?string
    {
        if (! $this->exists($media->path)) {
            return null;
        }

        if ($this->driver() === 'local') {
            return '/moments/media/'.$media->id;
        }

        return $this->url($media->path);
    }

    public function exists(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && Storage::disk($this->disk())->exists($path);
    }

    /**
     * A seekable file response, matching the clip store.
     *
     * A StreamedResponse answers a byte-range request with the whole file, so a
     * `<video>` pointed here cannot scrub; `BinaryFileResponse::prepare()` serves
     * the 206 itself.
     */
    public function response(?string $path, ?string $mime = null): ?BinaryFileResponse
    {
        if (! $this->exists($path)) {
            return null;
        }

        return Response::file(Storage::disk($this->disk())->path((string) $path), [
            'Content-Type' => $mime ?: 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
        ]);
    }

    private function disk(): string
    {
        return (string) config('atutu.moments.media_disk', 'local');
    }

    private function driver(): string
    {
        return (string) config('filesystems.disks.'.$this->disk().'.driver', 'local');
    }
}
