<?php

namespace App\Modules\MarketPrices\Support;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Item photos are public, so the stored path is handed back as a URL and the
 * items table keeps that URL, exactly like shop product covers.
 */
class MarketPriceImageStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, MarketPriceItem $item): string
    {
        $disk = $this->diskName();
        $path = $file->store('market-prices/items/'.$item->id, $disk);

        $this->queueMediaScan($disk, $path);

        return Storage::disk($disk)->url($path);
    }

    /**
     * Replaces an image, removing the file this class previously stored.
     * External URLs and files outside the item image folder are left alone.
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

        if (! str_starts_with($relative, 'market-prices/items/')) {
            return;
        }

        Storage::disk($this->diskName())->delete($relative);
    }

    public function maxKb(): int
    {
        return max(256, (int) config('market_prices.image_max_kb', 5120));
    }

    public function diskName(): string
    {
        return (string) config('market_prices.image_disk', 'public');
    }
}
