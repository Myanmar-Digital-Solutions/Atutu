<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Http\Resources\RestaurantResource;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopFollow;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\RestaurantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class RestaurantController extends Controller
{
    public function __construct(private readonly RestaurantService $restaurants) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'area_id' => ['nullable', 'integer', 'min:1'],
            'cuisine' => ['nullable', 'string', 'max:60'],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'max_delivery_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'max_delivery_fee' => ['nullable', 'integer', 'min:0'],
            'featured' => ['nullable', 'boolean'],
            'open_now' => ['nullable', 'boolean'],
            'offers' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:recommended,rating,eta,delivery_fee,newest'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->restaurants->list([
            'q' => $validated['q'] ?? null,
            'area_id' => $validated['area_id'] ?? null,
            'cuisine' => $validated['cuisine'] ?? null,
            'min_rating' => $validated['min_rating'] ?? null,
            'max_delivery_minutes' => $validated['max_delivery_minutes'] ?? null,
            'max_delivery_fee' => $validated['max_delivery_fee'] ?? null,
            'featured' => $request->boolean('featured'),
            'open_now' => $request->boolean('open_now'),
            'offers' => $request->boolean('offers'),
            'sort' => $validated['sort'] ?? 'recommended',
            'page' => $validated['page'] ?? 1,
            'limit' => $validated['limit'] ?? 50,
        ]);

        $restaurants = $result['items'];

        $this->decorate($restaurants, $request);

        return response()->json([
            'data' => $restaurants
                ->map(fn (Vendor $vendor) => (new RestaurantResource($vendor))->resolve($request))
                ->values()
                ->all(),
            'total' => $result['total'],
            'has_more' => $result['has_more'],
            'page' => $result['page'],
            'filters' => [
                'cuisine' => $validated['cuisine'] ?? null,
                'sort' => $validated['sort'] ?? 'recommended',
                'open_now' => $request->boolean('open_now'),
                'offers' => $request->boolean('offers'),
            ],
        ]);
    }

    public function cuisines(): JsonResponse
    {
        return response()->json([
            'data' => $this->restaurants->cuisines(),
        ]);
    }

    public function dishes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'vendor_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'bestsellers' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $dishes = $this->restaurants->dishes([
            'q' => $validated['q'] ?? null,
            'vendor_id' => $validated['vendor_id'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'bestsellers' => $request->boolean('bestsellers'),
            'limit' => $validated['limit'] ?? 30,
        ]);

        return response()->json([
            'data' => $dishes
                ->map(function (Product $product) use ($request): array {
                    $vendor = $product->vendor;

                    return [
                        'product' => (new ProductResource($product))->resolve($request),
                        'restaurant' => $vendor === null ? null : [
                            'id' => $vendor->id,
                            'name' => $vendor->name,
                            'slug' => $vendor->slug,
                            'logo_url' => $vendor->logo_url,
                            'delivery_minutes' => $vendor->estimatedDeliveryMinutes(),
                            'delivery_fee' => $vendor->effectiveShippingFee(),
                            'free_delivery_threshold' => $vendor->free_shipping_threshold === null
                                ? null
                                : (int) $vendor->free_shipping_threshold,
                        ],
                    ];
                })
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, string $restaurant): JsonResponse
    {
        $vendor = $this->restaurants->find($restaurant);

        if ($vendor === null) {
            abort(404);
        }

        $this->decorate(collect([$vendor]), $request);

        $menu = $this->restaurants->menu($vendor, $request);

        return response()->json([
            'restaurant' => (new RestaurantResource($vendor))->resolve($request),
            'vouchers' => $this->restaurants->vouchersFor($vendor),
            'categories' => $menu['categories'],
            'uncategorized' => $menu['uncategorized'],
        ]);
    }

    /**
     * Attach favourite, follower and review context with a single query each.
     *
     * @param  Collection<int, Vendor>  $restaurants
     */
    private function decorate(Collection $restaurants, Request $request): void
    {
        if ($restaurants->isEmpty()) {
            return;
        }

        $vendorIds = $restaurants->pluck('id')->all();
        $userId = $request->user()?->id;

        $favorites = $userId === null
            ? []
            : ShopFollow::query()
                ->where('user_id', $userId)
                ->whereIn('vendor_id', $vendorIds)
                ->pluck('vendor_id')
                ->all();

        $followers = ShopFollow::query()
            ->whereIn('vendor_id', $vendorIds)
            ->selectRaw('vendor_id, COUNT(*) AS total')
            ->groupBy('vendor_id')
            ->pluck('total', 'vendor_id');

        $businessIds = $restaurants
            ->flatMap(fn (Vendor $vendor) => $vendor->businesses->pluck('id'))
            ->all();

        $reviews = $businessIds === []
            ? collect()
            : BusinessReview::query()
                ->whereIn('business_id', $businessIds)
                ->selectRaw('business_id, COUNT(*) AS total')
                ->groupBy('business_id')
                ->pluck('total', 'business_id');

        // One coupon query for the whole page instead of one per restaurant.
        $coupons = Coupon::query()
            ->active()
            ->where(fn ($query) => $query
                ->where('applies_to', Coupon::APPLIES_ALL)
                ->orWhereIn('vendor_id', $vendorIds))
            ->where(fn ($query) => $query
                ->whereNull('usage_limit')
                ->orWhereColumn('used_count', '<', 'usage_limit'))
            ->orderBy('min_subtotal')
            ->get();

        $platformOffer = $coupons->first(fn (Coupon $coupon) => $coupon->applies_to === Coupon::APPLIES_ALL);
        $vendorOffers = $coupons
            ->whereNotNull('vendor_id')
            ->groupBy('vendor_id')
            ->map(fn ($group) => $group->first());

        foreach ($restaurants as $vendor) {
            foreach ($vendor->businesses as $business) {
                $business->setAttribute('reviews_count', (int) ($reviews[$business->id] ?? 0));
            }

            $offer = $vendorOffers->get($vendor->id) ?? $platformOffer;

            $vendor->setAttribute('is_favorite', in_array($vendor->id, $favorites, false));
            $vendor->setAttribute('followers_count', (int) ($followers[$vendor->id] ?? 0));
            $vendor->setAttribute('offer_label', $offer?->label());
            $vendor->setAttribute('has_offers', $offer !== null);
        }
    }
}
