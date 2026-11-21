<?php

namespace App\Modules\Mingalarpar\Support;

use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MarketBillProofStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, MarketRedemption $redemption): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $name = now()->format('YmdHis').'-'.Str::lower(Str::random(16)).'.'.$extension;
        $directory = 'mingalarpar/bills/'.$redemption->merchant_id.'/'.$redemption->id;

        $this->disk()->putFileAs($directory, $file, $name);

        $path = $directory.'/'.$name;

        $this->queueMediaScan((string) config('mingalarpar.market.image_disk', 'local'), $path);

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
            $ttl = max(60, (int) config('mingalarpar.market.image_url_ttl', 21600));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable $exception) {
            Log::warning('Mingalarpar bill proof URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function disk()
    {
        return Storage::disk((string) config('mingalarpar.market.image_disk', 'local'));
    }
}
