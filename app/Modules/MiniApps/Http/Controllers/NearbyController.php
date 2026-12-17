<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\BusinessResource;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationContext;
use App\Modules\Shared\Support\LocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NearbyController extends Controller
{
    public function index(Request $request, LocationResolver $locations, GeoService $geo): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'city' => ['nullable', 'string', 'max:60'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'radius' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'category' => ['nullable', 'string', 'max:40'],
            'subcategory' => ['nullable', 'string', 'max:60'],
            'business_type' => ['nullable', 'string', 'max:40'],
            'tag' => ['nullable', 'string', 'max:40'],
            'amenity' => ['nullable', 'string', 'max:60'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
            'has_shop' => ['nullable', 'boolean'],
            'has_promotions' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'verified' => ['nullable', 'boolean'],
            'open_now' => ['nullable', 'boolean'],
            'price_level' => ['nullable', 'integer', 'between:1,4'],
            'min_rating' => ['nullable', 'numeric', 'between:0,5'],
            'sort' => ['nullable', Rule::in(['distance', 'rating', 'price', 'name'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $context = $locations->resolve($request);
        $requestedLat = $validated['lat'] ?? $validated['latitude'] ?? null;
        $requestedLng = $validated['lng'] ?? $validated['longitude'] ?? null;

        $lat = $requestedLat !== null
            ? (float) $requestedLat
            : ($context->isUserDerived() ? $context->latitude : null);
        $lng = $requestedLng !== null
            ? (float) $requestedLng
            : ($context->isUserDerived() ? $context->longitude : null);

        if ($lat === null && $context->isUserDerived() && $context->city !== null) {
            [$lat, $lng] = $this->cityCenter($context->city) ?? [$lat, $lng];
        }

        if ($lat === null || $lng === null) {
            throw ValidationException::withMessages([
                'lat' => ['Provide lat and lng, or save a location, to search nearby.'],
            ]);
        }

        $radius = (float) ($validated['radius_km'] ?? $validated['radius'] ?? 10);
        $limit = (int) ($validated['limit'] ?? 30);
        $page = (int) ($validated['page'] ?? 1);
        $offset = ($page - 1) * $limit;
        $sort = $validated['sort'] ?? 'distance';

        $bounds = $geo->boundingBox($lat, $lng, $radius);

        $query = Business::query()
            ->active()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [$bounds['min_lat'], $bounds['max_lat']])
            ->whereBetween('longitude', [$bounds['min_lng'], $bounds['max_lng']])
            ->with([
                'area',
                'diningVenue',
                'vendors' => fn ($vendorQuery) => $vendorQuery->withCount('products'),
            ])
            ->withCount([
                'reviews',
                'promotions' => fn ($promotionQuery) => $promotionQuery->visible(),
            ])
            ->withAvg('reviews', 'rating');

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $query->search(trim($validated['q']));
        }

        if (isset($validated['subcategory']) && trim($validated['subcategory']) !== '') {
            $query->where('subcategory', trim($validated['subcategory']));
        }

        if (isset($validated['business_type']) && trim($validated['business_type']) !== '') {
            $query->ofType(trim($validated['business_type']));
        }

        if (isset($validated['tag']) && trim($validated['tag']) !== '') {
            $query->tagged(trim($validated['tag']));
        }

        if (isset($validated['amenity']) && trim($validated['amenity']) !== '') {
            $query->withAmenity(trim($validated['amenity']));
        }

        if (isset($validated['payment_method']) && trim($validated['payment_method']) !== '') {
            $query->acceptsPayment(trim($validated['payment_method']));
        }

        if (isset($validated['price_level'])) {
            $query->where('price_level', (int) $validated['price_level']);
        }

        if (isset($validated['min_rating'])) {
            $query->where('rating', '>=', (float) $validated['min_rating']);
        }

        if ($request->boolean('featured')) {
            $query->featured();
        }

        if ($request->boolean('has_promotions')) {
            $query->whereHas('promotions', fn ($promotionQuery) => $promotionQuery->visible());
        }

        if ($request->boolean('verified')) {
            $query->whereHas('vendors', fn ($vendorQuery) => $vendorQuery
                ->where('status', Vendor::STATUS_ACTIVE)
                ->where('is_verified', true));
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $city = trim($validated['city']);
            $query->whereHas('area', fn ($inner) => $inner->where('city', $city));
        }

        if ($request->boolean('has_shop')) {
            $query->withActiveShop();
        }

        // The exact distance filter runs in PHP, so the query is capped. Ordering
        // before the cap keeps the rows the caller asked for (nearest / best rated /
        // cheapest / alphabetical) instead of an arbitrary slice of the bounding box,
        // which in a dense township could drop the closest shop entirely.
        match ($sort) {
            'rating' => $query->orderByDesc('rating'),
            'price' => $query->orderBy('price_level')->orderByDesc('rating'),
            'name' => $query->orderBy('name'),
            default => $query->orderByRaw('ABS(latitude - ?) + ABS(longitude - ?)', [$lat, $lng]),
        };

        $candidates = $query->limit(500)->get();
        $truncated = $candidates->count() >= 500;

        $rows = $candidates
            ->map(fn (Business $business): array => [
                'business' => $business,
                'distance' => $geo->distanceKm($lat, $lng, $business->latitude, $business->longitude),
            ])
            ->filter(fn (array $row) => $row['distance'] <= $radius);

        if ($request->boolean('open_now')) {
            $rows = $rows->filter(fn (array $row) => $row['business']->isOpenNow());
        }

        $counts = array_fill_keys(Business::CATEGORIES, 0);
        foreach ($rows as $row) {
            $category = (string) $row['business']->category;
            $counts[$category] = ($counts[$category] ?? 0) + 1;
        }

        if (isset($validated['category'])) {
            $rows = $rows->filter(fn (array $row) => $row['business']->category === $validated['category']);
        }

        $rows = $rows->sort(function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'rating' => [(float) ($b['business']->reviews_avg_rating ?? $b['business']->rating), $a['distance']]
                    <=> [(float) ($a['business']->reviews_avg_rating ?? $a['business']->rating), $b['distance']],
                'price' => [(int) ($a['business']->price_level ?? 1), $a['distance']]
                    <=> [(int) ($b['business']->price_level ?? 1), $b['distance']],
                'name' => strcmp(mb_strtolower($a['business']->name), mb_strtolower($b['business']->name)),
                default => $a['distance'] <=> $b['distance'],
            };
        });

        $total = $rows->count();
        $hasMore = $total > $offset + $limit;
        $rows = $rows->slice($offset, $limit)->values();

        return response()->json([
            'data' => $rows
                ->map(function (array $row) use ($request): array {
                    $row['business']->setAttribute('distance_km', round($row['distance'], 2));

                    return (new BusinessResource($row['business']))->resolve($request);
                })
                ->all(),
            'center' => [
                'latitude' => $lat,
                'longitude' => $lng,
                'radius_km' => $radius,
                'city' => $context->city,
                'source' => $requestedLat !== null ? LocationContext::SOURCE_REQUEST : $context->source,
            ],
            'total' => $total,
            'returned' => $rows->count(),
            'page' => $page,
            'has_more' => $hasMore,
            'truncated' => $truncated,
            'counts' => $counts,
            'sort' => $sort,
        ]);
    }

    /**
     * City-level fallback for viewers who know their city but carry no
     * coordinates (e.g. a profile location of "Yangon, Myanmar").
     *
     * @return array{0: float, 1: float}|null
     */
    private function cityCenter(string $city): ?array
    {
        foreach ((array) config('geo.cities', []) as $name => $coords) {
            if (strcasecmp((string) $name, $city) === 0) {
                return [(float) $coords['latitude'], (float) $coords['longitude']];
            }
        }

        return null;
    }
}
