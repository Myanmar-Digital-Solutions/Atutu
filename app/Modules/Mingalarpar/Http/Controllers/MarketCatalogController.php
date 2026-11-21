<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketCategoryResource;
use App\Modules\Mingalarpar\Http\Resources\MarketLocationResource;
use App\Modules\Mingalarpar\Http\Resources\MarketMerchantResource;
use App\Modules\Mingalarpar\Http\Resources\MarketOfferResource;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Services\MarketCatalogService;
use App\Modules\Mingalarpar\Services\MarketMemberService;
use App\Modules\MiniApps\Http\Resources\PromotionResource;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarketCatalogController extends Controller
{
    public function home(Request $request, MarketCatalogService $catalog): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:100'],
        ]);

        $data = $catalog->home($this->viewer($request), $validated);
        $viewer = $this->viewer($request);
        $recentlyViewed = $viewer === null ? collect() : app(MarketMemberService::class)->recentlyViewed($viewer);

        return response()->json([
            'data' => [
                'categories' => $data['categories']
                    ->map(fn (MarketCategory $category) => (new MarketCategoryResource($category))->resolve($request))
                    ->values()
                    ->all(),
                'popular_categories' => $data['popular_categories']
                    ->map(fn (MarketCategory $category) => (new MarketCategoryResource($category))->resolve($request))
                    ->values()
                    ->all(),
                'featured_offers' => $this->offerList($request, $data['featured_offers']),
                'new_offers' => $this->offerList($request, $data['new_offers']),
                'trending_offers' => $this->offerList($request, $data['trending_offers']),
                'recommended_offers' => $this->offerList($request, $data['recommended_offers']),
                'recently_viewed_offers' => $this->offerList($request, $recentlyViewed),
                'expiring_offers' => $this->offerList($request, $data['expiring_offers']),
                'nearby_offers' => $this->offerList($request, $data['nearby_offers']),
                'featured_merchants' => $data['featured_merchants']
                    ->map(fn (MarketMerchant $merchant) => (new MarketMerchantResource($merchant))->resolve($request))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function categories(Request $request, MarketCatalogService $catalog): JsonResponse
    {
        return response()->json([
            'data' => $catalog->categories()
                ->map(fn (MarketCategory $category) => (new MarketCategoryResource($category))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function category(Request $request, string $slug, MarketCatalogService $catalog): JsonResponse
    {
        $category = $catalog->categoryBySlug($slug);

        $category->load(['children', 'parent']);
        $category->loadCount(['offers as available_offers_count' => fn ($query) => $query->available()]);

        return response()->json([
            'data' => (new MarketCategoryResource($category))->resolve($request),
        ]);
    }

    public function categoryOffers(Request $request, string $slug, MarketCatalogService $catalog): JsonResponse
    {
        $category = $catalog->categoryBySlug($slug);
        $filters = $this->offerFilters($request);
        $filters['category'] = $category->slug;

        return $this->paginated($catalog->offers($filters, $this->viewer($request)), $request);
    }

    public function offers(Request $request, MarketCatalogService $catalog): JsonResponse
    {
        return $this->paginated(
            $catalog->offers($this->offerFilters($request), $this->viewer($request)),
            $request,
        );
    }

    public function offer(Request $request, string $slug, MarketCatalogService $catalog, MarketMemberService $members): JsonResponse
    {
        $viewer = $this->viewer($request);
        $offer = $catalog->offerBySlug($slug, $viewer);

        if ($viewer !== null) {
            $members->recordView($viewer, $offer);
        }

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function recentlyViewed(Request $request, MarketMemberService $members): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $offers = $members->recentlyViewed($request->user(), (int) ($validated['limit'] ?? 20));

        return response()->json([
            'data' => $this->offerList($request, $offers),
        ]);
    }

    public function merchants(Request $request, MarketCatalogService $catalog, LocationResolver $locations): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:140'],
            'featured' => ['nullable', 'boolean'],
            'city' => ['nullable', 'string', 'max:80'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $context = $locations->resolve($request);

        if (empty($validated['city'])
            && ! isset($validated['latitude'])
            && $context->isUserDerived()
            && $context->city !== null) {
            $validated['city'] = $context->city;
        }

        return $this->paginated($catalog->merchants($validated), $request);
    }

    public function merchant(Request $request, string $slug, MarketCatalogService $catalog): JsonResponse
    {
        $merchant = $catalog->merchantBySlug($slug);

        return response()->json([
            'data' => (new MarketMerchantResource($merchant))->resolve($request),
        ]);
    }

    public function merchantOffers(Request $request, string $slug, MarketCatalogService $catalog): JsonResponse
    {
        $merchant = $catalog->merchantBySlug($slug);
        $filters = $this->offerFilters($request);
        $filters['merchant'] = $merchant->slug;

        return $this->paginated($catalog->offers($filters, $this->viewer($request)), $request);
    }

    public function merchantLocations(Request $request, string $slug, MarketCatalogService $catalog): JsonResponse
    {
        $merchant = $catalog->merchantBySlug($slug);

        return response()->json([
            'data' => $merchant->locations
                ->map(fn (MarketLocation $location) => (new MarketLocationResource($location))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function promotions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $promotions = Promotion::query()
            ->visible()
            ->with('business')
            ->whereIn('business_id', MarketMerchant::query()
                ->whereNotNull('business_id')
                ->where('status', MarketMerchant::STATUS_APPROVED)
                ->select('business_id'))
            ->orderByRaw('ends_at IS NULL')
            ->orderBy('ends_at')
            ->orderByDesc('id')
            ->limit((int) ($validated['limit'] ?? 10))
            ->get();

        return response()->json([
            'data' => $promotions
                ->map(fn (Promotion $promotion) => (new PromotionResource($promotion))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function search(Request $request, MarketCatalogService $catalog): JsonResponse
    {
        $filters = $this->offerFilters($request);
        $results = $catalog->search($filters, $this->viewer($request));
        $paginator = $results['offers'];

        return response()->json([
            'data' => [
                'offers' => collect($paginator->items())
                    ->map(fn (MarketOffer $offer) => (new MarketOfferResource($offer))->resolve($request))
                    ->values()
                    ->all(),
                'categories' => $results['categories']
                    ->map(fn (MarketCategory $category) => (new MarketCategoryResource($category))->resolve($request))
                    ->values()
                    ->all(),
                'merchants' => $results['merchants']
                    ->map(fn (MarketMerchant $merchant) => (new MarketMerchantResource($merchant))->resolve($request))
                    ->values()
                    ->all(),
            ],
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function suggestions(Request $request, MarketCatalogService $catalog): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        return response()->json([
            'data' => $catalog->suggestions((string) $validated['q']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function offerFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:140'],
            'merchant' => ['nullable', 'string', 'max:180'],
            'discount_type' => ['nullable', Rule::in(MarketOffer::DISCOUNT_TYPES)],
            'featured' => ['nullable', 'boolean'],
            'requires_membership' => ['nullable', 'boolean'],
            'min_discount' => ['nullable', 'integer', 'min:0'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'ends_before' => ['nullable', 'date'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'sort' => ['nullable', Rule::in(['featured', 'newest', 'popular', 'ending', 'discount'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
    }

    private function viewer(Request $request): ?User
    {
        return $request->user('sanctum');
    }

    private function offerList(Request $request, $offers): array
    {
        return collect($offers)
            ->map(fn (MarketOffer $offer) => (new MarketOfferResource($offer))->resolve($request))
            ->values()
            ->all();
    }

    private function paginated(LengthAwarePaginator $paginator, Request $request): JsonResponse
    {
        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn ($item) => match (true) {
                    $item instanceof MarketOffer => (new MarketOfferResource($item))->resolve($request),
                    $item instanceof MarketMerchant => (new MarketMerchantResource($item))->resolve($request),
                    $item instanceof MarketCategory => (new MarketCategoryResource($item))->resolve($request),
                    default => $item,
                })
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    /**
     * @return array<string, int|bool>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'has_more' => $paginator->hasMorePages(),
        ];
    }
}
