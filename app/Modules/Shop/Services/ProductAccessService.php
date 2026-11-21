<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Support\DigitalProductStorage;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

class ProductAccessService
{
    public function __construct(private readonly DigitalProductStorage $storage) {}

    public function owns(User $user, Product $product): bool
    {
        if (! $product->isDigital() || ! $product->hasDigitalFile()) {
            return false;
        }

        return OrderItem::query()
            ->where('product_id', $product->id)
            ->whereHas('order', fn ($query) => $query
                ->where('user_id', $user->id)
                ->where('payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED]))
            ->exists();
    }

    /**
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public function ownedProductIds(User $user, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return OrderItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('order', fn ($query) => $query
                ->where('user_id', $user->id)
                ->where('payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED]))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function accessFor(User $user, Product $product): array
    {
        $owned = $this->owns($user, $product);
        $url = $owned ? $this->storage->temporaryUrl($product->digital_path) : null;
        $ttl = max(60, (int) config('atutu.shop.digital_url_ttl', 3600));

        return [
            'owned' => $owned,
            'can_stream' => $owned && $product->isMusic() && $url !== null,
            'can_download' => $owned && $url !== null,
            'stream_url' => $owned && $product->isMusic() ? $url : null,
            'download_url' => $url,
            'expires_at' => $url === null ? null : now()->addSeconds($ttl)->toIso8601String(),
            'file' => $product->digitalMetadata(),
        ];
    }

    /**
     * @return Collection<int, array{product: Product, access: array<string, mixed>}>
     */
    public function library(User $user): Collection
    {
        $productIds = OrderItem::query()
            ->whereNotNull('product_id')
            ->whereHas('order', fn ($query) => $query
                ->where('user_id', $user->id)
                ->where('payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED]))
            ->orderByDesc('id')
            ->pluck('product_id')
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return collect();
        }

        return Product::withTrashed()
            ->whereIn('id', $productIds)
            ->with([
                'vendor',
                'publisher:id,name,slug,logo_url',
                'royaltySplits.user:id,name',
                'royaltySplits.publisher:id,name',
            ])
            ->get()
            ->filter(fn (Product $product): bool => $product->isDigital() && $product->hasDigitalFile())
            ->sortByDesc(fn (Product $product): int => (int) $productIds->search($product->id))
            ->values()
            ->map(fn (Product $product): array => [
                'product' => $product,
                'access' => $this->accessFor($user, $product),
            ]);
    }
}
