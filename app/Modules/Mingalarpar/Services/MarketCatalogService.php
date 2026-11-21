<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketOfferView;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Support\MarketOfferImageStorage;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Str;

class MarketCatalogService
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * @return Collection<int, MarketCategory>
     */
    public function categories(): Collection
    {
        return MarketCategory::query()
            ->active()
            ->with('children')
            ->withCount(['offers as available_offers_count' => fn (Builder $query) => $this->availableOffers($query)])
            ->ordered()
            ->get();
    }

    public function categoryBySlug(string $slug): MarketCategory
    {
        return MarketCategory::query()
            ->active()
            ->where('slug', $slug)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function offers(array $filters, ?User $user = null): LengthAwarePaginator
    {
        $query = $this->offerQuery($user);
        $this->applyOfferFilters($query, $filters);

        $limit = min(50, max(1, (int) ($filters['limit'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        if (isset($filters['latitude'], $filters['longitude'])) {
            return $this->nearbyPaginator($query, $filters, $limit, $page);
        }

        match ($filters['sort'] ?? 'featured') {
            'newest' => $query->latest('mingalarpar_market_offers.created_at')->latest('mingalarpar_market_offers.id'),
            'popular' => $query->orderByDesc('redemption_count')->latest('mingalarpar_market_offers.id'),
            'ending' => $query->orderByRaw('ends_at IS NULL')->orderBy('ends_at')->latest('mingalarpar_market_offers.id'),
            'discount' => $query->orderByDesc('discount_value')->latest('mingalarpar_market_offers.id'),
            default => $query->orderByDesc('is_featured')->latest('mingalarpar_market_offers.id'),
        };

        return $query->paginate($limit, ['*'], 'page', $page);
    }

    public function offerBySlug(string $slug, ?User $user = null): MarketOffer
    {
        $offer = $this->offerQuery($user)
            ->where('slug', $slug)
            ->firstOrFail();

        $offer->increment('view_count');

        return $offer;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function merchants(array $filters): LengthAwarePaginator
    {
        $query = MarketMerchant::query()
            ->approved()
            ->with(['locations' => fn ($query) => $query->active()->with('hours')])
            ->withCount(['offers as available_offers_count' => fn (Builder $query) => $this->availableOffers($query)]);

        if (! empty($filters['q'])) {
            $like = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('name', 'like', $like)
                ->orWhere('description', 'like', $like));
        }

        if (! empty($filters['category'])) {
            $query->whereHas('offers.category', fn (Builder $query) => $query
                ->where('slug', $filters['category']));
        }

        if (! empty($filters['city'])) {
            $query->whereHas('locations', fn (Builder $query) => $query
                ->active()
                ->where('city', $filters['city']));
        }

        if (array_key_exists('featured', $filters)) {
            $query->where('is_featured', filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['latitude'], $filters['longitude'])) {
            return $this->nearbyMerchants($query, $filters);
        }

        $query->orderByDesc('is_featured')->orderBy('name');

        return $query->paginate(
            min(50, max(1, (int) ($filters['limit'] ?? 20))),
            ['*'],
            'page',
            max(1, (int) ($filters['page'] ?? 1)),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function nearbyMerchants(Builder $query, array $filters): LengthAwarePaginator
    {
        $latitude = (float) $filters['latitude'];
        $longitude = (float) $filters['longitude'];
        $radius = max(1.0, min(100.0, (float) ($filters['radius_km'] ?? 10)));
        $limit = min(50, max(1, (int) ($filters['limit'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $merchants = $query->get()
            ->map(function (MarketMerchant $merchant) use ($latitude, $longitude): MarketMerchant {
                $distance = $merchant->locations
                    ->filter(fn ($location) => $location->latitude !== null && $location->longitude !== null)
                    ->map(fn ($location) => $this->distanceKm(
                        $latitude,
                        $longitude,
                        (float) $location->latitude,
                        (float) $location->longitude,
                    ))
                    ->min();

                $merchant->setAttribute('distance_km', $distance === null ? null : round($distance, 2));

                return $merchant;
            })
            ->filter(fn (MarketMerchant $merchant) => $merchant->distance_km !== null && $merchant->distance_km <= $radius)
            ->sortBy('distance_km')
            ->values();

        return new Paginator(
            $merchants->slice(($page - 1) * $limit, $limit)->values(),
            $merchants->count(),
            $limit,
            $page,
        );
    }

    public function merchantBySlug(string $slug): MarketMerchant
    {
        return MarketMerchant::query()
            ->approved()
            ->where('slug', $slug)
            ->with([
                'locations' => fn ($query) => $query->active()->with('hours'),
                'offers' => fn ($query) => $this->availableOffers($query)->orderByDesc('is_featured'),
                'offers.category',
                'offers.media',
            ])
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function home(?User $user, array $filters = []): array
    {
        $base = fn () => $this->offerQuery($user);
        $categories = $this->categories();

        return [
            'categories' => $categories,
            'popular_categories' => $categories
                ->sortByDesc('available_offers_count')
                ->take(8)
                ->values(),
            'featured_offers' => $base()->where('is_featured', true)->latest('mingalarpar_market_offers.id')->limit(8)->get(),
            'new_offers' => $base()->latest('published_at')->latest('mingalarpar_market_offers.id')->limit(8)->get(),
            'trending_offers' => $base()->orderByDesc('redemption_count')->orderByDesc('view_count')->limit(8)->get(),
            'recommended_offers' => $this->recommendedOffers($user, $base),
            'expiring_offers' => $base()
                ->whereNotNull('ends_at')
                ->orderBy('ends_at')
                ->limit(8)
                ->get(),
            'featured_merchants' => MarketMerchant::query()
                ->approved()
                ->where('is_featured', true)
                ->withCount(['offers as available_offers_count' => fn (Builder $query) => $this->availableOffers($query)])
                ->limit(6)
                ->get(),
            'nearby_offers' => isset($filters['latitude'], $filters['longitude'])
                ? $this->nearbyCollection($base(), $filters)->take(8)->values()
                : collect(),
        ];
    }

    /**
     * Offers from the categories a member already engages with, excluding
     * offers they have already redeemed. Falls back to trending offers.
     *
     * @param  callable(): Builder  $base
     * @return Collection<int, MarketOffer>
     */
    private function recommendedOffers(?User $user, callable $base): Collection
    {
        if ($user === null) {
            return collect();
        }

        $redeemedOfferIds = MarketRedemption::query()
            ->where('user_id', $user->id)
            ->whereIn('status', MarketRedemption::COUNTED_STATUSES)
            ->distinct()
            ->pluck('offer_id');

        $viewedOfferIds = MarketOfferView::query()
            ->where('user_id', $user->id)
            ->pluck('offer_id');

        $excludedOfferIds = $redeemedOfferIds->merge($viewedOfferIds)->unique()->values();

        $categoryIds = collect()
            ->merge(
                MarketOffer::query()
                    ->whereHas('favorites', fn (Builder $query) => $query->where('user_id', $user->id))
                    ->whereNotNull('category_id')
                    ->pluck('category_id')
            )
            ->merge(
                MarketOfferView::query()
                    ->where('user_id', $user->id)
                    ->join('mingalarpar_market_offers as viewed_offers', 'viewed_offers.id', '=', 'mingalarpar_market_offer_views.offer_id')
                    ->whereNotNull('viewed_offers.category_id')
                    ->pluck('viewed_offers.category_id')
            )
            ->filter()
            ->unique()
            ->take(5)
            ->values();

        if ($categoryIds->isEmpty()) {
            return collect();
        }

        return $base()
            ->whereIn('category_id', $categoryIds)
            ->when($excludedOfferIds->isNotEmpty(), fn (Builder $query) => $query
                ->whereNotIn('mingalarpar_market_offers.id', $excludedOfferIds))
            ->orderByDesc('is_featured')
            ->orderByDesc('redemption_count')
            ->latest('mingalarpar_market_offers.id')
            ->limit(8)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function search(array $filters, ?User $user = null): array
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return [
            'offers' => $this->offers($filters, $user),
            'categories' => $term === ''
                ? collect()
                : MarketCategory::query()
                    ->active()
                    ->where(fn (Builder $query) => $query
                        ->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')
                        ->orWhere('description', 'like', '%'.addcslashes($term, '%_\\').'%'))
                    ->ordered()
                    ->limit(8)
                    ->get(),
            'merchants' => $term === ''
                ? collect()
                : MarketMerchant::query()
                    ->approved()
                    ->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')
                    ->orderBy('name')
                    ->limit(8)
                    ->get(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function suggestions(string $term): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return ['categories' => [], 'merchants' => [], 'offers' => []];
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return [
            'categories' => MarketCategory::query()
                ->active()
                ->where('name', 'like', $like)
                ->ordered()
                ->limit(5)
                ->get(['id', 'slug', 'name', 'icon'])
                ->map(fn (MarketCategory $category) => [
                    'type' => 'category',
                    'slug' => $category->slug,
                    'label' => $category->name,
                    'icon' => $category->icon,
                ])
                ->all(),
            'merchants' => MarketMerchant::query()
                ->approved()
                ->where('name', 'like', $like)
                ->orderBy('name')
                ->limit(5)
                ->get(['id', 'slug', 'name', 'logo_url'])
                ->map(fn (MarketMerchant $merchant) => [
                    'type' => 'merchant',
                    'slug' => $merchant->slug,
                    'label' => $merchant->name,
                    'image_url' => $merchant->logo_url,
                ])
                ->all(),
            'offers' => $this->offerQuery(null)
                ->where('title', 'like', $like)
                ->latest('mingalarpar_market_offers.id')
                ->limit(5)
                ->get(['id', 'slug', 'title', 'cover_url'])
                ->map(fn (MarketOffer $offer) => [
                    'type' => 'offer',
                    'slug' => $offer->slug,
                    'label' => $offer->title,
                    'image_url' => app(MarketOfferImageStorage::class)->url($offer->cover_url),
                ])
                ->all(),
        ];
    }

    private function availableOffers(Builder|Relation $query): Builder|Relation
    {
        return $query->available()
            ->whereHas('merchant', fn (Builder $merchant) => $merchant->approved());
    }

    private function offerQuery(?User $user): Builder
    {
        return MarketOffer::query()
            ->available()
            ->whereHas('merchant', fn (Builder $query) => $query->approved())
            ->with([
                'merchant:id,name,slug,logo_url,status',
                'category:id,slug,name,icon',
                'media',
                'locations:id,name,address,city,township,latitude,longitude,is_primary',
            ])
            ->withCount('favorites')
            ->when($user !== null, fn (Builder $query) => $query->withExists([
                'favorites as is_favorite' => fn (Builder $favorites) => $favorites->where('user_id', $user->id),
            ]));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyOfferFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['q'])) {
            $query->search((string) $filters['q']);
        }

        if (! empty($filters['category'])) {
            $query->whereHas('category', fn (Builder $query) => $query
                ->where('slug', $filters['category']));
        }

        if (! empty($filters['merchant'])) {
            $query->whereHas('merchant', fn (Builder $query) => $query
                ->where('slug', $filters['merchant']));
        }

        if (! empty($filters['discount_type'])) {
            $query->where('discount_type', $filters['discount_type']);
        }

        if (array_key_exists('featured', $filters)) {
            $query->where('is_featured', filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        if (array_key_exists('requires_membership', $filters)) {
            $query->where('requires_membership', filter_var($filters['requires_membership'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['ends_before'])) {
            $query->whereNotNull('ends_at')->where('ends_at', '<=', $filters['ends_before']);
        }

        if (! empty($filters['min_discount'])) {
            $query->where('discount_value', '>=', (int) $filters['min_discount']);
        }

        if (! empty($filters['location_id'])) {
            $query->whereHas('locations', fn (Builder $query) => $query
                ->whereKey((int) $filters['location_id']));
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function nearbyPaginator(Builder $query, array $filters, int $limit, int $page): LengthAwarePaginator
    {
        $offers = $this->nearbyCollection($query, $filters);

        return new Paginator(
            $offers->slice(($page - 1) * $limit, $limit)->values(),
            $offers->count(),
            $limit,
            $page,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, MarketOffer>
     */
    private function nearbyCollection(Builder $query, array $filters): Collection
    {
        $latitude = (float) $filters['latitude'];
        $longitude = (float) $filters['longitude'];
        $radius = max(1.0, min(100.0, (float) ($filters['radius_km'] ?? 10)));

        return $query->get()
            ->map(function (MarketOffer $offer) use ($latitude, $longitude): MarketOffer {
                $distance = $offer->locations
                    ->filter(fn ($location) => $location->latitude !== null && $location->longitude !== null)
                    ->map(fn ($location) => $this->distanceKm($latitude, $longitude, (float) $location->latitude, (float) $location->longitude))
                    ->min();

                $offer->setAttribute('distance_km', $distance === null ? null : round($distance, 2));

                return $offer;
            })
            ->filter(fn (MarketOffer $offer) => $offer->distance_km !== null && $offer->distance_km <= $radius)
            ->sortBy('distance_km')
            ->values();
    }

    private function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        return $this->geo->distanceKm($fromLat, $fromLng, $toLat, $toLng);
    }

    public function slugFor(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'offer';
        $slug = $base;
        $suffix = 2;

        while (MarketOffer::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public function merchantSlugFor(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'merchant';
        $slug = $base;
        $suffix = 2;

        while (MarketMerchant::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
