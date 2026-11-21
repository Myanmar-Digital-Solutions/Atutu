<?php

namespace App\Modules\MarketPrices\Services;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cross-links a market-price item to the commerce mini apps: shops, shop
 * products, dishes, promotions, coupons, memberships and bus lines.
 */
class RelatedContentService
{
    /**
     * Item categories that speak the language of a particular business type.
     *
     * @var array<string, list<string>>
     */
    private const BUSINESS_CATEGORIES = [
        'restaurants' => [Business::CATEGORY_RESTAURANT, Business::CATEGORY_CAFE],
        'digital' => [Business::CATEGORY_RETAIL],
        'transport' => [Business::CATEGORY_SERVICE],
    ];

    /**
     * @var list<string>
     */
    private const DEFAULT_BUSINESS_CATEGORIES = [Business::CATEGORY_RETAIL];

    /**
     * @return array<string, mixed>
     */
    public function forItem(MarketPriceItem $item, ?int $price = null, ?float $latitude = null, ?float $longitude = null): array
    {
        $category = (string) ($item->category?->slug ?? '');
        $businessCategories = self::BUSINESS_CATEGORIES[$category] ?? self::DEFAULT_BUSINESS_CATEGORIES;
        $terms = $this->searchTerms($item);

        return [
            'businesses' => $this->businesses($businessCategories, $category, $latitude, $longitude),
            'products' => $this->products($item, $category, $terms),
            'dishes' => $category === 'restaurants' ? $this->dishes($item, $terms) : [],
            'promotions' => $this->promotions($businessCategories, $terms, $category),
            'coupons' => $this->coupons(),
            'membership' => $this->membership($price),
            'bus_routes' => $category === 'transport' ? $this->busRoutes() : [],
        ];
    }

    /**
     * @param  list<string>  $categories
     * @return list<array<string, mixed>>
     */
    private function businesses(array $categories, string $category, ?float $latitude, ?float $longitude): array
    {
        $query = Business::query()
            ->active()
            ->whereIn('category', $categories)
            ->with('area:id,name,slug');

        if ($category === 'digital') {
            $query->where(function (Builder $query): void {
                foreach (['book', 'music', 'gallery', 'stationery'] as $word) {
                    $query->orWhere('name', 'like', '%'.$word.'%')
                        ->orWhere('description', 'like', '%'.$word.'%');
                }
            });
        }

        $rows = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('rating')
            ->limit(4)
            ->get();

        if ($rows->isEmpty()) {
            $rows = Business::query()
                ->active()
                ->with('area:id,name,slug')
                ->orderByDesc('is_featured')
                ->orderByDesc('rating')
                ->limit(4)
                ->get();
        }

        if ($latitude !== null && $longitude !== null) {
            $rows = $rows->sortBy(fn (Business $business) => $this->distanceKm(
                $latitude,
                $longitude,
                (float) $business->latitude,
                (float) $business->longitude,
            ))->values();
        }

        return $rows->map(fn (Business $business): array => [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'category' => $business->category,
            'description' => $business->description,
            'address' => $business->address,
            'logo_url' => $business->logo_url,
            'cover_url' => $business->cover_url,
            'rating' => $business->rating,
            'price_level' => $business->price_level,
            'area' => $business->area === null ? null : [
                'name' => $business->area->name,
                'slug' => $business->area->slug,
            ],
            'distance_km' => $latitude === null || $longitude === null || $business->latitude === null
                ? null
                : round($this->distanceKm($latitude, $longitude, (float) $business->latitude, (float) $business->longitude), 2),
        ])->values()->all();
    }

    /**
     * @param  list<string>  $terms
     * @return list<array<string, mixed>>
     */
    private function products(MarketPriceItem $item, string $category, array $terms): array
    {
        $type = $category === 'digital' ? $this->digitalType($item) : Product::TYPE_PHYSICAL;

        $linked = $this->visibleProducts()
            ->where('item_id', $item->id)
            ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->limit(4)
            ->get();

        if ($linked->isNotEmpty()) {
            return $linked->map(fn (Product $product): array => $this->productPayload($product))->values()->all();
        }

        $query = $this->visibleProducts()
            ->where('product_type', $type)
            ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->limit(4);

        $this->searchProducts($query, $terms);

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $rows = $this->visibleProducts()
                ->where('product_type', $type)
                ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
                ->orderByDesc('is_featured')
                ->orderBy('name')
                ->limit(4)
                ->get();
        }

        return $rows->map(fn (Product $product): array => $this->productPayload($product))->values()->all();
    }

    /**
     * @param  list<string>  $terms
     * @return list<array<string, mixed>>
     */
    private function dishes(MarketPriceItem $item, array $terms): array
    {
        $linked = Product::query()
            ->where('is_active', true)
            ->approvedSubmission()
            ->where('item_id', $item->id)
            ->whereHas('vendor', fn (Builder $query) => $query->active()->restaurant())
            ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->limit(4)
            ->get();

        if ($linked->isNotEmpty()) {
            return $linked->map(function (Product $product): array {
                $payload = $this->productPayload($product);
                $vendor = $product->vendor;

                $payload['restaurant'] = $vendor === null ? null : [
                    'id' => $vendor->id,
                    'name' => $vendor->name,
                    'slug' => $vendor->slug,
                    'logo_url' => $vendor->logo_url,
                    'delivery_minutes' => $vendor->estimatedDeliveryMinutes(),
                    'delivery_fee' => $vendor->effectiveShippingFee(),
                ];

                return $payload;
            })->values()->all();
        }

        $query = Product::query()
            ->where('is_active', true)
            ->approvedSubmission()
            ->where('product_type', Product::TYPE_PHYSICAL)
            ->whereHas('vendor', fn (Builder $query) => $query->active()->restaurant())
            ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->limit(4);

        $this->searchProducts($query, $terms);

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $rows = Product::query()
                ->where('is_active', true)
                ->approvedSubmission()
                ->where('product_type', Product::TYPE_PHYSICAL)
                ->whereHas('vendor', fn (Builder $query) => $query->active()->restaurant())
                ->with(['vendor:id,name,slug,logo_url', 'category:id,name,slug'])
                ->orderByDesc('is_featured')
                ->orderBy('name')
                ->limit(4)
                ->get();
        }

        return $rows->map(function (Product $product): array {
            $payload = $this->productPayload($product);
            $vendor = $product->vendor;

            $payload['restaurant'] = $vendor === null ? null : [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'slug' => $vendor->slug,
                'logo_url' => $vendor->logo_url,
                'delivery_minutes' => $vendor->estimatedDeliveryMinutes(),
                'delivery_fee' => $vendor->effectiveShippingFee(),
            ];

            return $payload;
        })->values()->all();
    }

    /**
     * @param  list<string>  $businessCategories
     * @param  list<string>  $terms
     * @return list<array<string, mixed>>
     */
    private function promotions(array $businessCategories, array $terms, string $category): array
    {
        $query = Promotion::query()
            ->visible()
            ->with('business:id,name,slug,category,logo_url')
            ->orderBy('ends_at')
            ->orderByDesc('id')
            ->limit(4);

        if ($category !== '' || $terms !== []) {
            $query->where(function (Builder $query) use ($businessCategories, $terms): void {
                $query->whereHas('business', fn (Builder $query) => $query->whereIn('category', $businessCategories));

                foreach ($terms as $term) {
                    $like = '%'.addcslashes($term, '%_\\').'%';
                    $query->orWhere('title', 'like', $like)
                        ->orWhere('description', 'like', $like);
                }
            });
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $rows = Promotion::query()
                ->visible()
                ->with('business:id,name,slug,category,logo_url')
                ->orderByDesc('id')
                ->limit(4)
                ->get();
        }

        return $rows->map(fn (Promotion $promotion): array => [
            'id' => $promotion->id,
            'title' => $promotion->title,
            'description' => $promotion->description,
            'code' => $promotion->code,
            'discount_label' => $promotion->discount_label,
            'image_url' => $promotion->image_url,
            'ends_at' => optional($promotion->ends_at)->toIso8601String(),
            'business' => $promotion->business === null ? null : [
                'id' => $promotion->business->id,
                'name' => $promotion->business->name,
                'slug' => $promotion->business->slug,
                'category' => $promotion->business->category,
                'logo_url' => $promotion->business->logo_url,
            ],
        ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function coupons(): array
    {
        return Coupon::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->whereNull('usage_limit')
                ->orWhereColumn('used_count', '<', 'usage_limit'))
            ->orderBy('members_only')
            ->orderBy('min_subtotal')
            ->orderBy('id')
            ->limit(3)
            ->get()
            ->map(fn (Coupon $coupon): array => [
                'id' => $coupon->id,
                'code' => $coupon->code,
                'name' => $coupon->name,
                'label' => $coupon->label(),
                'description' => $coupon->description,
                'min_subtotal' => (int) $coupon->min_subtotal,
                'members_only' => (bool) $coupon->members_only,
                'ends_at' => optional($coupon->ends_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membership(?int $price): ?array
    {
        $plan = MembershipPlan::query()->active()->ordered()->first();

        if ($plan === null) {
            return null;
        }

        $saving = $price === null || $price <= 0 ? 0 : $plan->discountAmountFor($price);

        return [
            'plan' => [
                'id' => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'price' => $plan->monthlyPrice(),
                'currency' => $plan->currency,
                'discount_percent' => (int) $plan->discount_percent,
                'min_spend_for_discount' => $plan->minSpendForDiscount(),
                'max_discount_amount' => $plan->maxDiscountAmount(),
            ],
            'member_price' => $saving > 0 && $price !== null ? max(0, $price - $saving) : null,
            'saving' => $saving > 0 ? $saving : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function busRoutes(): array
    {
        return BusRoute::query()
            ->active()
            ->ordered()
            ->limit(4)
            ->get()
            ->map(fn (BusRoute $route): array => [
                'id' => $route->id,
                'line_number' => $route->line_number,
                'origin' => $route->origin,
                'destination' => $route->destination,
                'fare' => (int) $route->fare,
                'service_start' => $route->service_start,
                'service_end' => $route->service_end,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $terms
     */
    private function searchProducts(Builder $query, array $terms): void
    {
        if ($terms === []) {
            return;
        }

        $query->where(function (Builder $query) use ($terms): void {
            foreach ($terms as $index => $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $method = $index === 0 ? 'where' : 'orWhere';
                $query->{$method}('name', 'like', $like)
                    ->orWhere('description', 'like', $like);
            }
        });
    }

    private function visibleProducts(): Builder
    {
        return Product::query()
            ->where('is_active', true)
            ->approvedSubmission()
            ->where(fn (Builder $query) => $query
                ->whereNull('vendor_id')
                ->orWhereHas('vendor', fn (Builder $query) => $query->active()));
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(Product $product): array
    {
        $vendor = $product->vendor;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'product_type' => $product->product_type,
            'image_url' => $product->image_url,
            'price' => (int) $product->price,
            'effective_price' => $product->effectivePrice(),
            'currency' => $product->currency ?: (string) config('atutu.shop.currency', 'MMK'),
            'in_stock' => ! $product->tracksStock() || (int) $product->stock_quantity > 0,
            'requires_variant' => false,
            'on_sale' => $product->isOnSale(),
            'category' => $product->category === null ? null : [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ],
            'vendor' => $vendor === null ? null : [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'slug' => $vendor->slug,
                'logo_url' => $vendor->logo_url,
            ],
        ];
    }

    private function digitalType(MarketPriceItem $item): string
    {
        $haystack = mb_strtolower($item->slug.' '.$item->name.' '.$item->keywords);

        return str_contains($haystack, 'book') || str_contains($haystack, 'ebook') || str_contains($haystack, 'read')
            ? Product::TYPE_EBOOK
            : Product::TYPE_MUSIC;
    }

    /**
     * @return list<string>
     */
    private function searchTerms(MarketPriceItem $item): array
    {
        $terms = collect([$item->name])
            ->merge(preg_split('/[\s,،]+/u', (string) $item->keywords, -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->map(fn ($term) => trim((string) $term))
            ->filter(fn (string $term) => mb_strlen($term) >= 3)
            ->unique(fn (string $term) => mb_strtolower($term))
            ->take(4)
            ->values();

        return $terms->all();
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        if ($lat2 === 0.0 && $lng2 === 0.0) {
            return PHP_FLOAT_MAX;
        }

        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
