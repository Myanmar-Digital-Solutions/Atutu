<?php

namespace App\Modules\Shop\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shop\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DigitalProductStorage
{
    use ScansMedia;

    /**
     * @return array{path: string, name: string, mime: ?string, size: int}
     */
    public function store(UploadedFile $file, Product $product): array
    {
        $name = Str::limit(
            Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'digital',
            80,
            '',
        );
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $fileName = $name.'-'.Str::lower(Str::random(10)).'.'.$extension;
        $directory = 'shop-digital/'.($product->vendor_id ?? 'platform').'/'.$product->id;

        $this->disk()->putFileAs($directory, $file, $fileName);

        $path = $directory.'/'.$fileName;

        $this->queueMediaScan((string) config('atutu.shop.digital_disk', 'local'), $path);

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
        ];
    }

    /**
     * Free preview clips live beside the paid file on the private disk, so the
     * full track is never exposed by the preview link.
     *
     * @return array{path: string, name: string, mime: ?string, size: int}
     */
    public function storePreview(UploadedFile $file, Product $product): array
    {
        $name = Str::limit(
            Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'preview',
            80,
            '',
        );
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'mp3');
        $fileName = $name.'-preview-'.Str::lower(Str::random(10)).'.'.$extension;
        $directory = 'shop-previews/'.($product->vendor_id ?? 'platform').'/'.$product->id;

        $this->disk()->putFileAs($directory, $file, $fileName);

        $path = $directory.'/'.$fileName;

        $this->queueMediaScan((string) config('atutu.shop.digital_disk', 'local'), $path);

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
        ];
    }

    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->disk()->delete($path);
    }

    public function previewUrl(?string $path): ?string
    {
        return $this->temporaryUrl($path);
    }

    public function temporaryUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            if (! $this->disk()->exists($path)) {
                return null;
            }

            $ttl = max(60, (int) config('atutu.shop.digital_url_ttl', 3600));

            return $this->disk()->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable $exception) {
            Log::warning('Digital product URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function disk()
    {
        return Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
    }
}
