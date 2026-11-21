<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Marketplace\Http\Resources\MarketplaceListingResource;
use App\Modules\Marketplace\Models\MarketplaceFavorite;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceListingImage;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Services\MarketplaceService;
use App\Modules\Marketplace\Support\MarketplaceImageStorage;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MarketplaceListingController extends Controller
{
    public function index(Request $request, LocationResolver $locations, GeoService $geo): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'listing_type' => ['nullable', Rule::in(MarketplaceListing::LISTING_TYPES)],
            'sale_mode' => ['nullable', Rule::in(MarketplaceListing::SALE_MODES)],
            'category' => ['nullable', Rule::in(MarketplaceListing::CATEGORIES)],
            'condition' => ['nullable', Rule::in(MarketplaceListing::CONDITIONS)],
            'price_type' => ['nullable', Rule::in(MarketplaceListing::PRICE_TYPES)],
            'location' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:'.(int) config('geo.max_radius_km', 100)],
            'seller_id' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['newest', 'price_low', 'price_high', 'popular', 'ending', 'distance'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.marketplace.list_limit', 30));
        $viewer = $request->user();
        $context = $locations->resolve($request);

        $center = isset($validated['latitude'], $validated['longitude'])
            ? [(float) $validated['latitude'], (float) $validated['longitude']]
            : ($context->isUserDerived() && $context->hasCoordinates()
                ? [$context->latitude, $context->longitude]
                : null);

        $radius = isset($validated['radius_km']) ? (float) $validated['radius_km'] : null;
        $sort = $validated['sort'] ?? 'newest';

        if ($radius !== null && $center === null) {
            throw ValidationException::withMessages([
                'latitude' => ['Provide latitude and longitude, or save a location, to use a radius.'],
            ]);
        }

        $query = MarketplaceListing::query()
            ->visible()
            ->with(['seller', 'images'])
            ->withExists([
                'favorites as is_saved' => fn (Builder $query) => $query->where('user_id', $viewer->id),
            ]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('model', 'like', $term)
                    ->orWhere('location', 'like', $term);
            });
        }

        foreach (['listing_type', 'sale_mode', 'category', 'condition', 'price_type'] as $field) {
            if (isset($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        if (isset($validated['seller_id'])) {
            $query->where('user_id', (int) $validated['seller_id']);
        }

        $requestedCity = $validated['location'] ?? $validated['city'] ?? null;

        if ($requestedCity === null
            && ! isset($validated['latitude'])
            && $context->isUserDerived()
            && $context->city !== null) {
            $requestedCity = $context->city;
        }

        if ($requestedCity !== null && trim((string) $requestedCity) !== '') {
            $query->where('location', 'like', '%'.addcslashes(trim((string) $requestedCity), '%_\\').'%');
        }

        if (isset($validated['min_price'])) {
            $query->where('price', '>=', (int) $validated['min_price']);
        }

        if (isset($validated['max_price'])) {
            $query->where('price', '<=', (int) $validated['max_price']);
        }

        if (array_key_exists('featured', $validated)) {
            $query->where('is_featured', filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->orderByDesc('is_featured');

        match ($sort) {
            'price_low' => $query->reorder()->orderByRaw('price IS NULL')->orderBy('price')->latest('id'),
            'price_high' => $query->reorder()->orderByRaw('price IS NULL')->orderByDesc('price')->latest('id'),
            'popular' => $query->reorder()->orderByDesc('views_count')->latest('id'),
            'ending' => $query->reorder()->orderByRaw('expires_at IS NULL')->orderBy('expires_at'),
            'distance' => $query->latest('id'),
            default => $query->latest('id'),
        };

        $page = max(1, (int) ($validated['page'] ?? 1));

        if ($center !== null && ($radius !== null || $sort === 'distance')) {
            return $this->nearbyResponse($query, $request, $geo, $center[0], $center[1], $radius, $sort, $limit, $page);
        }

        $paginator = $query->paginate($limit, ['*'], 'page', $page);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketplaceListing $listing) => (new MarketplaceListingResource($listing))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    /**
     * Distance filtering/sorting runs in PHP because SQLite (used by the test
     * suite) has no trigonometry functions.
     */
    private function nearbyResponse(
        Builder $query,
        Request $request,
        GeoService $geo,
        float $latitude,
        float $longitude,
        ?float $radius,
        string $sort,
        int $limit,
        int $page,
    ): JsonResponse {
        $query->whereNotNull('latitude')->whereNotNull('longitude');

        if ($radius !== null) {
            $box = $geo->boundingBox($latitude, $longitude, $radius);
            $query->whereBetween('latitude', [$box['min_lat'], $box['max_lat']])
                ->whereBetween('longitude', [$box['min_lng'], $box['max_lng']]);
        }

        $listings = $query->limit(1000)->get()
            ->map(function (MarketplaceListing $listing) use ($geo, $latitude, $longitude): MarketplaceListing {
                $distance = $geo->distanceKm(
                    $latitude,
                    $longitude,
                    (float) $listing->latitude,
                    (float) $listing->longitude,
                );

                $listing->setAttribute('distance_km', round($distance, 2));

                return $listing;
            });

        if ($radius !== null) {
            $listings = $listings->filter(fn (MarketplaceListing $listing) => $listing->distance_km <= $radius);
        }

        if ($sort === 'distance') {
            $listings = $listings->sortBy('distance_km');
        }

        $listings = $listings->values();
        $total = $listings->count();
        $items = $listings->slice(($page - 1) * $limit, $limit)->values();

        return response()->json([
            'data' => $items
                ->map(fn (MarketplaceListing $listing) => (new MarketplaceListingResource($listing))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $limit)),
                'per_page' => $limit,
                'total' => $total,
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }

    public function meta(MarketplaceService $service): JsonResponse
    {
        $labels = fn (array $values): array => array_map(
            fn (string $value) => ['value' => $value, 'label' => Str::headline($value)],
            $values,
        );

        return response()->json([
            'data' => [
                'currency' => $service->currency(),
                'default_expiry_days' => $service->defaultExpiryDays(),
                'max_expiry_days' => $service->maxExpiryDays(),
                'max_images' => $service->maxImages(),
                'image_max_kb' => $service->imageMaxKb(),
                'max_active_listings' => $service->maxActiveListings(),
                'listing_types' => $labels(MarketplaceListing::LISTING_TYPES),
                'sale_modes' => $labels(MarketplaceListing::SALE_MODES),
                'categories' => $labels(MarketplaceListing::CATEGORIES),
                'conditions' => $labels(MarketplaceListing::CONDITIONS),
                'price_types' => $labels(MarketplaceListing::PRICE_TYPES),
                'delivery_options' => $labels(MarketplaceListing::DELIVERY_OPTIONS),
                'statuses' => MarketplaceListing::STATUSES,
                'seller_statuses' => MarketplaceListing::SELLER_STATUSES,
                'offer_statuses' => MarketplaceOffer::STATUSES,
                'sort_options' => $labels(['newest', 'price_low', 'price_high', 'popular', 'ending', 'distance']),
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketplaceListing::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = MarketplaceListing::query()
            ->where('user_id', $request->user()->id)
            ->with(['seller', 'images'])
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(function (MarketplaceListing $listing) use ($request) {
                    $listing->setAttribute('is_saved', false);

                    return (new MarketplaceListingResource($listing))->resolve($request);
                })
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function saved(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = MarketplaceListing::query()
            ->visible()
            ->whereIn(
                'id',
                MarketplaceFavorite::query()
                    ->where('user_id', $viewer->id)
                    ->select('marketplace_listing_id'),
            )
            ->with(['seller', 'images'])
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(function (MarketplaceListing $listing) use ($request) {
                    $listing->setAttribute('is_saved', true);

                    return (new MarketplaceListingResource($listing))->resolve($request);
                })
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function sellerListings(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = MarketplaceListing::query()
            ->visible()
            ->where('user_id', $user->id)
            ->with(['seller', 'images'])
            ->withExists([
                'favorites as is_saved' => fn (Builder $query) => $query->where('user_id', $viewer->id),
            ])
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketplaceListing $listing) => (new MarketplaceListingResource($listing))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function show(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $viewer = $request->user();
        $soldPrivate = $listing->isPrivate() && $listing->status === MarketplaceListing::STATUS_SOLD;

        abort_if(! $listing->isVisible() && ! $listing->isOwnedBy($viewer) && ! $soldPrivate, 404);

        $service->touchViews($listing, $viewer);

        $listing->load(['seller', 'images']);
        $listing->setAttribute('is_saved', $service->isFavorite($viewer, $listing));

        if ($listing->isPrivate()) {
            $listing->setAttribute('my_offer', null);
            $listing->setAttribute('my_private_offer', $listing->isOwnedBy($viewer)
                ? null
                : PointBidPrivateOffer::query()
                    ->where('marketplace_listing_id', $listing->id)
                    ->where('user_id', $viewer->id)
                    ->whereIn('status', [PointBidPrivateOffer::STATUS_PENDING, PointBidPrivateOffer::STATUS_SELECTED])
                    ->latest('id')
                    ->first());

            $auction = PointBidAuction::query()
                ->with(['winner', 'currentBid.user'])
                ->where('marketplace_listing_id', $listing->id)
                ->latest('id')
                ->first();

            $myAuctionBid = $auction === null
                ? null
                : PointBidAuctionBid::query()
                    ->where('pointbid_auction_id', $auction->id)
                    ->where('user_id', $viewer->id)
                    ->latest('id')
                    ->first();

            $auction?->setAttribute('my_bid', $myAuctionBid);

            $listing->setAttribute('pointbid_auction', $auction);
        } else {
            $listing->setAttribute('my_private_offer', null);
            $listing->setAttribute('my_offer', $listing->isOwnedBy($viewer) ? null : $service->myOffer($viewer, $listing));
            $listing->setAttribute('pointbid_auction', null);
        }

        $listing->setAttribute('similar', $service->similar($listing, $viewer));

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function store(Request $request, MarketplaceService $service): JsonResponse
    {
        $validated = $request->validate($this->rules($service));

        $listing = $service->create($request->user(), $validated);

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ], 201);
    }

    public function update(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $this->assertOwner($request, $listing);

        $validated = $request->validate($this->rules($service, partial: true));

        $listing = $service->update($listing, $validated);
        $listing->setAttribute('is_saved', $service->isFavorite($request->user(), $listing));

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function updateStatus(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $this->assertOwner($request, $listing);

        $validated = $request->validate([
            'status' => ['required', Rule::in(MarketplaceListing::SELLER_STATUSES)],
        ]);

        $listing = $service->updateStatus($listing, $validated['status']);
        $listing->setAttribute('is_saved', $service->isFavorite($request->user(), $listing));

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function destroy(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $this->assertOwner($request, $listing);

        $service->delete($listing);

        return response()->json(null, 204);
    }

    public function favorite(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $service->favorite($request->user(), $listing, true);

        $listing->load(['seller', 'images']);
        $listing->setAttribute('is_saved', true);

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function unfavorite(Request $request, MarketplaceListing $listing, MarketplaceService $service): JsonResponse
    {
        $service->favorite($request->user(), $listing, false);

        $listing->load(['seller', 'images']);
        $listing->setAttribute('is_saved', false);

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function uploadImages(
        Request $request,
        MarketplaceListing $listing,
        MarketplaceService $service,
        MarketplaceImageStorage $storage,
    ): JsonResponse {
        $this->assertOwner($request, $listing);

        $existing = $listing->images()->count();
        $remaining = $service->maxImages() - $existing;

        if ($remaining <= 0) {
            throw ValidationException::withMessages([
                'images' => ['This listing already has the maximum number of photos.'],
            ]);
        }

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.$remaining],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$service->imageMaxKb()],
        ]);

        $position = (int) $listing->images()->max('position');

        foreach ($request->file('images', []) as $file) {
            $position++;
            $path = $storage->store($file, $listing);

            MarketplaceListingImage::query()->create([
                'marketplace_listing_id' => $listing->id,
                'path' => $path,
                'position' => $position,
            ]);
        }

        $listing->refresh()->load(['seller', 'images']);
        $listing->setAttribute('is_saved', $service->isFavorite($request->user(), $listing));

        return response()->json([
            'data' => (new MarketplaceListingResource($listing))->resolve($request),
        ]);
    }

    public function destroyImage(
        Request $request,
        MarketplaceListing $listing,
        int $image,
        MarketplaceImageStorage $storage,
    ): JsonResponse {
        $this->assertOwner($request, $listing);

        $record = MarketplaceListingImage::query()
            ->where('marketplace_listing_id', $listing->id)
            ->findOrFail($image);

        $storage->delete($record->path);
        $record->delete();

        return response()->json(null, 204);
    }

    private function assertOwner(Request $request, MarketplaceListing $listing): void
    {
        abort_unless($listing->isOwnedBy($request->user()), 403);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(MarketplaceService $service, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'title' => [$required, 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:10000'],
            'listing_type' => [$required, Rule::in(MarketplaceListing::LISTING_TYPES)],
            'sale_mode' => ['sometimes', Rule::in(MarketplaceListing::SALE_MODES)],
            'category' => [$required, Rule::in(MarketplaceListing::CATEGORIES)],
            'condition' => ['nullable', Rule::in(MarketplaceListing::CONDITIONS)],
            'price_type' => [$required, Rule::in(MarketplaceListing::PRICE_TYPES)],
            'price' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'location' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'delivery_options' => ['nullable', 'array', 'max:3'],
            'delivery_options.*' => [Rule::in(MarketplaceListing::DELIVERY_OPTIONS)],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.$service->maxExpiryDays()],
        ];
    }
}
