<?php

namespace App\Modules\Shop\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shop\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Product cover and gallery images are public, so the stored path is handed
 * back as a URL and every caller keeps the URL in the database.
 */
class ProductImageStorage
{
    use ScansMedia;

    public const MAX_KB = 5120;

    public function store(UploadedFile $file, Product $product): string
    {
        $disk = $this->diskName();
        $path = $file->store($this->directory($product), $disk);

        $this->queueMediaScan($disk, $path);

        return Storage::disk($disk)->url($path);
    }

    /**
     * Replaces an image, removing the file this class previously stored.
     * External URLs and files outside the product image folder are left alone.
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

        if (! str_starts_with($relative, 'shop-products/')) {
            return;
        }

        Storage::disk($this->diskName())->delete($relative);
    }

    public function directory(Product $product): string
    {
        return 'shop-products/'.$product->id;
    }

    public function diskName(): string
    {
        return (string) config('atutu.shop.image_disk', 'public');
    }
}
