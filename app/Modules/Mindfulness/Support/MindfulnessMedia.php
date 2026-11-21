<?php

namespace App\Modules\Mindfulness\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class MindfulnessMedia
{
    use ScansMedia;

    public function storeCover(UploadedFile $file): string
    {
        $path = $file->store('mindfulness/covers', $this->disk());

        $this->queueMediaScan($this->disk(), $path);

        return $path;
    }

    public function storeMedia(UploadedFile $file, string $type): string
    {
        $path = $file->store('mindfulness/'.$type, $this->disk());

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

    public function exists(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && Storage::disk($this->disk())->exists($path);
    }

    public function absolutePath(string $path): ?string
    {
        return Storage::disk($this->disk())->path($path);
    }

    public function disk(): string
    {
        return (string) config('atutu.mindfulness.media_disk', 'local');
    }
}
