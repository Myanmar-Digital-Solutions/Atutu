<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductView;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

class ShopRecommendationService
{
    public function __construct(private readonly ShopCatalogService $catalog) {}

    /**
     * Products picked from the customer's browsing and purchase signals,
     * padded with curated catalog items when history is thin.
     *
     * @return Collection<int, Product>
     */
    public function forYou(User $user, int $limit = 8): Collection
    {
        $limit = max(1, min(24, $limit));

        $viewedIds = ProductView::query()
            ->where('user_id', $user->id)
            ->orderByDesc('viewed_at')
            ->limit(30)
            ->pluck('product_id')
            ->unique()
            ->values();

        $purchasedIds = $this->purchasedProductIds($user);

        $signals = Product::query()
            ->whereIn('id', $viewedIds->all())
            ->get(['shop_category_id', 'vendor_id', 'brand']);

        $categoryIds = $signals->pluck('shop_category_id')->filter()->unique()->values();
        $vendorIds = $signals->pluck('vendor_id')->filter()->unique()->values();
        $brands = $signals->pluck('brand')->filter()->unique()->values();

        $excluded = $viewedIds->merge($purchasedIds)->unique()->values();

        $query = $this->catalog->visibleProducts()
            ->when($excluded->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $excluded->all()));

        if ($categoryIds->isNotEmpty() || $vendorIds->isNotEmpty() || $brands->isNotEmpty()) {
            $query->where(function ($query) use ($categoryIds, $vendorIds, $brands): void {
                if ($categoryIds->isNotEmpty()) {
                    $query->orWhereIn('shop_category_id', $categoryIds->all());
                }

                if ($vendorIds->isNotEmpty()) {
                    $query->orWhereIn('vendor_id', $vendorIds->all());
                }

                if ($brands->isNotEmpty()) {
                    $query->orWhereIn('brand', $brands->all());
                }
            });
        }

        $results = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($results->count() >= $limit) {
            return $results->values();
        }

        $fillIds = $excluded->merge($results->pluck('id'))->unique();

        $fill = $this->catalog->visibleProducts()
            ->whereNotIn('id', $fillIds->all())
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit - $results->count())
            ->get();

        return $results->concat($fill)->values();
    }

    /**
     * Previously bought products that are still visible in the catalog,
     * newest purchase first.
     *
     * @return Collection<int, Product>
     */
    public function buyAgain(User $user, int $limit = 8): Collection
    {
        $limit = max(1, min(24, $limit));

        $rows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)
            ->whereNotNull('order_items.product_id')
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->selectRaw('order_items.product_id, MAX(orders.created_at) AS last_bought_at, SUM(order_items.quantity) AS total_quantity')
            ->groupBy('order_items.product_id')
            ->orderByDesc('last_bought_at')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $products = $this->catalog->visibleProducts()
            ->whereIn('id', $rows->pluck('product_id')->all())
            ->get()
            ->keyBy('id');

        return $rows
            ->map(fn ($row) => $products->get((int) $row->product_id))
            ->filter()
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function purchasedProductIds(User $user): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)
            ->whereNotNull('order_items.product_id')
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->distinct()
            ->pluck('order_items.product_id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }
}
