<?php

namespace App\Modules\Shop\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class SellerDocumentStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, int $vendorId): string
    {
        $path = $file->store('seller-nrc/'.$vendorId, $this->disk());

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

    public function temporaryUrl(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $disk = Storage::disk($this->disk());

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.shop.nrc_url_ttl', 900));

            return $disk->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    private function disk(): string
    {
        return (string) config('atutu.shop.nrc_disk', 'local');
    }
}
