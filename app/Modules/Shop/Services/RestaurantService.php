<?php

namespace App\Modules\Shop\Services;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class RestaurantService
{
    /**
     * Restaurant storefronts, whether flagged as a restaurant seller or linked
     * to an active restaurant business listing.
     */
    public function baseQuery(): Builder
    {
        return Vendor::query()
            ->where('status', Vendor::STATUS_ACTIVE)
            ->where(function (Builder $query): void {
                $query->where('vendor_type', Vendor::TYPE_RESTAURANT)
                    ->orWhereHas('businesses', fn (Builder $query) => $query
                        ->where('is_active', true)
                        ->where('category', Business::CATEGORY_RESTAURANT));
            });
    }

    public function query(): Builder
    {
        return $this->baseQuery()
            ->with(['businesses' => fn ($query) => $query
                ->where('is_active', true)
                ->where('category', Business::CATEGORY_RESTAURANT)
                ->with('area')])
            ->withCount([
                'products' => fn (Builder $query) => $query->where('is_active', true),
                'menuCategories',
            ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: Collection<int, Vendor>, total: int, has_more: bool, page: int}
     */
    public function list(array $filters = []): array
    {
        $query = $this->query();

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhereHas('businesses', fn (Builder $query) => $query->where('name', 'like', $term));
            });
        }

        if (isset($filters['area_id'])) {
            $areaId = (int) $filters['area_id'];
            $query->whereHas('businesses', fn (Builder $query) => $query->where('area_id', $areaId));
        }

        if (isset($filters['cuisine']) && trim((string) $filters['cuisine']) !== '') {
            $cuisine = addcslashes(trim((string) $filters['cuisine']), '%_\\"');
            $query->where('cuisines', 'like', '%"'.$cuisine.'"%');
        }

        if (isset($filters['min_rating'])) {
            $rating = (float) $filters['min_rating'];
            $query->whereHas('businesses', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('category', Business::CATEGORY_RESTAURANT)
                ->where('rating', '>=', $rating));
        }

        if (isset($filters['max_delivery_minutes'])) {
            $query->whereRaw(
                'COALESCE(delivery_minutes, COALESCE(preparation_minutes, 20) + 15) <= ?',
                [(int) $filters['max_delivery_minutes']],
            );
        }

        if (isset($filters['max_delivery_fee'])) {
            $query->whereRaw(
                'COALESCE(shipping_fee, ?) <= ?',
                [$this->platformShippingFee(), (int) $filters['max_delivery_fee']],
            );
        }

        if (($filters['featured'] ?? false) === true) {
            $query->where('is_featured', true);
        }

        if (($filters['open_now'] ?? false) === true) {
            $query->where('accepts_orders', true);
        }

        if (($filters['offers'] ?? false) === true) {
            $this->applyOffersFilter($query);
        }

        $this->applySort($query, (string) ($filters['sort'] ?? 'recommended'));

        $limit = min(100, max(1, (int) ($filters['limit'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $results = $query->limit(500)->get();

        if (($filters['open_now'] ?? false) === true) {
            $results = $results
                ->filter(fn (Vendor $vendor): bool => $vendor->businesses
                    ->first(fn (Business $business): bool => $business->is_active
                        && $business->category === Business::CATEGORY_RESTAURANT)
                    ?->isOpenNow() ?? true)
                ->values();
        }

        $total = $results->count();
        $offset = ($page - 1) * $limit;

        return [
            'items' => $results->slice($offset, $limit)->values(),
            'total' => $total,
            'has_more' => $total > $offset + $limit,
            'page' => $page,
        ];
    }

    private function applyOffersFilter(Builder $query): void
    {
        $platformOffer = $this->activeCouponsQuery()
            ->where('applies_to', Coupon::APPLIES_ALL)
            ->exists();

        if ($platformOffer) {
            return;
        }

        $vendorIds = $this->activeCouponsQuery()
            ->whereNotNull('vendor_id')
            ->pluck('vendor_id')
            ->unique()
            ->values()
            ->all();

        $query->whereIn('id', $vendorIds === [] ? [0] : $vendorIds);
    }

    private function activeCouponsQuery(): Builder
    {
        return Coupon::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->whereNull('usage_limit')
                ->orWhereColumn('used_count', '<', 'usage_limit'));
    }

    /**
     * Distinct cuisines across active restaurants with a restaurant count.
     *
     * @return list<array{name: string, count: int}>
     */
    public function cuisines(): array
    {
        $counts = [];

        $this->baseQuery()
            ->whereNotNull('cuisines')
            ->pluck('cuisines')
            ->each(function ($cuisines) use (&$counts): void {
                $items = is_string($cuisines) ? json_decode($cuisines, true) : $cuisines;

                foreach ((array) $items as $cuisine) {
                    $name = trim((string) $cuisine);

                    if ($name === '') {
                        continue;
                    }

                    $counts[$name] = ($counts[$name] ?? 0) + 1;
                }
            });

        arsort($counts);

        return collect($counts)
            ->map(fn (int $count, string $name): array => ['name' => $name, 'count' => $count])
            ->values()
            ->all();
    }

    /**
     * Dish search across every restaurant menu.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Product>
     */
    public function dishes(array $filters = []): Collection
    {
        $vendorIds = $this->baseQuery()->select('id');

        $query = Product::query()
            ->where('is_active', true)
            ->whereIn('vendor_id', $vendorIds)
            ->with(['category', 'vendor.businesses', 'variants', 'images', 'optionGroups.options']);

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        if (isset($filters['vendor_id'])) {
            $query->where('vendor_id', (int) $filters['vendor_id']);
        }

        if (isset($filters['category_id'])) {
            $query->where('shop_category_id', (int) $filters['category_id']);
        }

        if (($filters['bestsellers'] ?? false) === true) {
            $query->where('is_featured', true);
        }

        return $query
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->limit((int) ($filters['limit'] ?? 30))
            ->get();
    }

    /**
     * Vouchers the customer can redeem at this restaurant.
     *
     * @return list<array<string, mixed>>
     */
    public function vouchersFor(Vendor $vendor): array
    {
        return $this->activeCouponsQuery()
            ->where(fn (Builder $query) => $query
                ->where('applies_to', Coupon::APPLIES_ALL)
                ->orWhere('vendor_id', $vendor->id))
            ->orderBy('min_subtotal')
            ->limit(10)
            ->get()
            ->map(fn (Coupon $coupon): array => [
                'id' => $coupon->id,
                'code' => $coupon->code,
                'name' => $coupon->name,
                'description' => $coupon->description,
                'label' => $coupon->label(),
                'min_subtotal' => (int) $coupon->min_subtotal,
                'members_only' => (bool) $coupon->members_only,
                'ends_at' => optional($coupon->ends_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    public function find(string|int $identifier): ?Vendor
    {
        return $this->query()
            ->where(function (Builder $query) use ($identifier): void {
                if (is_int($identifier) || ctype_digit((string) $identifier)) {
                    $query->where('id', (int) $identifier);
                } else {
                    $query->where('slug', (string) $identifier);
                }
            })
            ->first();
    }

    private function applySort(Builder $query, string $sort): void
    {
        $rating = Business::query()
            ->select('rating')
            ->whereColumn('businesses.vendor_id', 'vendors.id')
            ->where('is_active', true)
            ->where('category', Business::CATEGORY_RESTAURANT)
            ->orderByDesc('rating')
            ->limit(1);

        match ($sort) {
            'rating' => $query->orderByDesc($rating),
            'eta' => $query->orderByRaw(
                'COALESCE(delivery_minutes, COALESCE(preparation_minutes, 20) + 15) asc',
            ),
            'delivery_fee' => $query->orderByRaw('COALESCE(shipping_fee, ?) asc', [$this->platformShippingFee()]),
            'newest' => $query->orderByDesc('id'),
            default => $query
                ->orderByDesc('is_featured')
                ->orderByDesc('is_verified')
                ->orderBy('name'),
        };
    }

    private function platformShippingFee(): int
    {
        return max(0, (int) config('atutu.shop.shipping_fee', 0));
    }

    /**
     * Menu grouped by the restaurant's own categories.
     *
     * @return array{restaurant: Vendor, category_ids: list<int>, categories: list<array<string, mixed>>, uncategorized: list<array<string, mixed>>}
     */
    public function menu(Vendor $vendor, Request $request): array
    {
        $products = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('is_active', true)
            ->with(['category', 'vendor', 'variants', 'images', 'optionGroups.options'])
            ->orderBy('name')
            ->get();

        $categories = ShopCategory::query()
            ->where('vendor_id', $vendor->id)
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $grouped = $products->groupBy('shop_category_id');
        $categoryIds = $categories->pluck('id')->all();

        $menu = $categories
            ->map(fn (ShopCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'description' => $category->description,
                'items' => $this->items($grouped->get($category->id, collect()), $request),
            ])
            ->values()
            ->all();

        $leftovers = $products
            ->reject(fn (Product $product): bool => in_array((int) $product->shop_category_id, array_map('intval', $categoryIds), true))
            ->values();

        return [
            'restaurant' => $vendor,
            'category_ids' => $categoryIds,
            'categories' => $menu,
            'uncategorized' => $this->items($leftovers, $request),
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    private function items(Collection $products, Request $request): array
    {
        return $products
            ->map(fn (Product $product): array => (new ProductResource($product))->resolve($request))
            ->values()
            ->all();
    }
}
