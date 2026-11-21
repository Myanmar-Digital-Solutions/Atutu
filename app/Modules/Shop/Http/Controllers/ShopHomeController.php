<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\CategoryResource;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductView;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ShopAccountService;
use App\Modules\Shop\Services\ShopCatalogService;
use App\Modules\Shop\Services\ShopRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ShopHomeController extends Controller
{
    public function __construct(
        private readonly ShopCatalogService $catalog,
        private readonly ShopRecommendationService $recommendations,
        private readonly ShopAccountService $accounts,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $featured = $this->catalog->visibleProducts()
            ->where('is_featured', true)
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        if ($featured->isEmpty()) {
            $featured = $this->catalog->visibleProducts()
                ->orderByDesc('id')
                ->limit(8)
                ->get();
        }

        return response()->json([
            'categories' => $this->categories(),
            'featured' => $this->resourceList($featured, $request),
            'new_arrivals' => $this->resourceList(
                $this->catalog->visibleProducts()->orderByDesc('id')->limit(8)->get(),
                $request,
            ),
            'best_sellers' => $this->resourceList($this->bestSellers(), $request),
            'on_sale' => $this->resourceList(
                $this->catalog->visibleProducts()
                    ->whereRaw(
                        'CASE WHEN sale_price IS NOT NULL AND sale_price < price '
                        .'AND (sale_ends_at IS NULL OR sale_ends_at >= ?) THEN sale_price ELSE price END < price',
                        [now()],
                    )
                    ->orderByDesc('id')
                    ->limit(8)
                    ->get(),
                $request,
            ),
            'top_vendors' => $this->topVendors(),
            'recently_viewed' => $this->resourceList($this->recentlyViewed($request), $request),
            'for_you' => $this->resourceList($this->recommendations->forYou($user), $request),
            'buy_again' => $this->resourceList($this->recommendations->buyAgain($user), $request),
            'account' => $this->accounts->summary($user, $request),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categories(): array
    {
        return ShopCategory::query()
            ->where('is_active', true)
            ->withCount(['products' => function ($query): void {
                $query->where('is_active', true)
                    ->where(function ($query): void {
                        $query->whereNull('vendor_id')
                            ->orWhereHas('vendor', fn ($query) => $query->active());
                    });
            }])
            ->orderBy('position')
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(fn (ShopCategory $category) => (new CategoryResource($category))->resolve())
            ->all();
    }

    /**
     * @return Collection<int, Product>
     */
    private function bestSellers(): Collection
    {
        $ids = OrderItem::query()
            ->whereNotNull('product_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('product_id, SUM(quantity) AS sold')
            ->groupBy('product_id')
            ->orderByDesc('sold')
            ->limit(8)
            ->pluck('product_id');

        if ($ids->isEmpty()) {
            return collect();
        }

        $products = $this->catalog->visibleProducts()
            ->whereIn('id', $ids->all())
            ->get()
            ->keyBy('id');

        return $ids
            ->map(fn ($id) => $products->get($id))
            ->filter()
            ->values();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topVendors(): array
    {
        return Vendor::query()
            ->active()
            ->withCount(['products' => fn ($query) => $query->where('is_active', true)])
            ->with(['businessSubscriptions' => fn ($query) => $query->current()->with('plan')->latest('id')])
            ->orderByDesc('products_count')
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->filter(fn (Vendor $vendor): bool => $vendor->products_count > 0)
            ->map(fn (Vendor $vendor): array => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'slug' => $vendor->slug,
                'logo_url' => $vendor->logo_url,
                'is_verified' => (bool) $vendor->is_verified,
                'business_plan' => $vendor->businessSubscriptions->first()?->plan?->name,
                'products_count' => (int) $vendor->products_count,
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, Product>
     */
    private function recentlyViewed(Request $request): Collection
    {
        $user = $request->user();

        if ($user === null) {
            return collect();
        }

        $views = ProductView::query()
            ->where('user_id', $user->id)
            ->orderByDesc('viewed_at')
            ->limit(8)
            ->pluck('product_id');

        if ($views->isEmpty()) {
            return collect();
        }

        $products = $this->catalog->visibleProducts()
            ->whereIn('id', $views->all())
            ->get()
            ->keyBy('id');

        return $views
            ->map(fn ($id) => $products->get($id))
            ->filter()
            ->values();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    private function resourceList(Collection $products, Request $request): array
    {
        return $products
            ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
            ->values()
            ->all();
    }
}
