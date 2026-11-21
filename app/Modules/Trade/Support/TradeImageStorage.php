<?php

namespace App\Modules\Trade\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Trade\Models\TradeListing;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TradeImageStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, TradeListing $listing): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = now()->format('YmdHis').'-'.Str::lower(Str::random(16)).'.'.$extension;
        $directory = 'trades/'.$listing->user_id.'/'.$listing->id;

        $this->disk()->putFileAs($directory, $file, $name);

        $path = $directory.'/'.$name;

        $this->queueMediaScan((string) config('atutu.trades.image_disk', 'local'), $path);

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

        $disk = $this->disk();

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.trades.image_url_ttl', 21600));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable $exception) {
            Log::warning('Trade image URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function diskName(): string
    {
        return $this->disk();
    }

    private function disk()
    {
        return Storage::disk((string) config('atutu.trades.image_disk', 'local'));
    }
}
