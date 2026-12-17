<?php

namespace App\Modules\Shorts\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shorts\Models\Short;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Where a clip lives and who may see it play.
 *
 * Same shape as Moments' media store: a path on a configured disk, scanned after
 * upload, streamed through an endpoint that re-checks the viewer on every request —
 * a clip set to `followers` is not a URL somebody can paste.
 */
class ShortMedia
{
    use ScansMedia;

    public function store(UploadedFile $file, int $userId): string
    {
        $path = $file->store('shorts/'.$userId, $this->disk());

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
            $ttl = max(60, (int) config('atutu.shorts.media_url_ttl', 21600));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Local disks stream through the endpoint so every request is re-checked against
     * the clip's visibility; cloud disks keep using time-limited signed URLs.
     */
    public function urlFor(Short $short): ?string
    {
        if (! $this->exists($short->video_path)) {
            return null;
        }

        if ($this->driver() === 'local') {
            return '/shorts/media/'.$short->id;
        }

        return $this->url($short->video_path);
    }

    public function posterUrlFor(Short $short): ?string
    {
        if (! $this->exists($short->poster_path)) {
            return null;
        }

        return $this->url($short->poster_path);
    }

    public function exists(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && Storage::disk($this->disk())->exists($path);
    }

    /**
     * A seekable file response, not a bare stream.
     *
     * A StreamedResponse answers a byte-range request with the whole file, so a
     * `<video>` pointed here cannot scrub and Safari declines to play it at all.
     * `BinaryFileResponse::prepare()` serves the 206 itself.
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
        return (string) config('atutu.shorts.media_disk', 'local');
    }

    private function driver(): string
    {
        return (string) config('filesystems.disks.'.$this->disk().'.driver', 'local');
    }
}
