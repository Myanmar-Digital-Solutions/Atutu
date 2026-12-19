<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\BusinessResource;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BusinessController extends Controller
{
    public function index(Request $request, GeoService $geo): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:40'],
            'subcategory' => ['nullable', 'string', 'max:60'],
            'business_type' => ['nullable', 'string', 'max:40'],
            'tag' => ['nullable', 'string', 'max:40'],
            'amenity' => ['nullable', 'string', 'max:60'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'area' => ['nullable', 'string', 'max:140'],
            'city' => ['nullable', 'string', 'max:60'],
            'q' => ['nullable', 'string', 'max:100'],
            'featured' => ['nullable', 'boolean'],
            'has_shop' => ['nullable', 'boolean'],
            'has_promotions' => ['nullable', 'boolean'],
            'verified' => ['nullable', 'boolean'],
            'open_now' => ['nullable', 'boolean'],
            'price_level' => ['nullable', 'integer', 'between:1,4'],
            'min_rating' => ['nullable', 'numeric', 'between:0,5'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'sort' => ['nullable', Rule::in(['newest', 'rating', 'name', 'price', 'distance'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $sort = $validated['sort'] ?? 'newest';
        $page = (int) ($validated['page'] ?? 1);
        $offset = ($page - 1) * $limit;

        $query = Business::query()->active()
            ->with(['area', 'diningVenue', 'vendors' => fn ($query) => $query->withCount('products')])
            ->withCount([
                'reviews',
                'promotions' => fn ($promotionQuery) => $promotionQuery->visible(),
            ])
            ->withAvg('reviews', 'rating');

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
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

        if (isset($validated['area'])) {
            $area = $validated['area'];

            if (ctype_digit($area)) {
                $query->where('area_id', (int) $area);
            } else {
                $query->whereHas('area', fn ($query) => $query->where('slug', $area));
            }
        }

        if (isset($validated['city']) && trim($validated['city']) !== '') {
            $city = trim($validated['city']);
            $query->whereHas('area', fn ($inner) => $inner->where('city', $city));
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $query->search(trim($validated['q']));
        }

        if ($request->boolean('featured')) {
            $query->featured();
        }

        if ($request->boolean('has_shop')) {
            $query->withActiveShop();
        }

        if ($request->boolean('has_promotions')) {
            $query->whereHas('promotions', fn ($promotionQuery) => $promotionQuery->visible());
        }

        if ($request->boolean('verified')) {
            $query->whereHas('vendors', fn ($vendorQuery) => $vendorQuery
                ->where('status', Vendor::STATUS_ACTIVE)
                ->where('is_verified', true));
        }

        if (isset($validated['price_level'])) {
            $query->where('price_level', (int) $validated['price_level']);
        }

        if (isset($validated['min_rating'])) {
            $query->where('rating', '>=', (float) $validated['min_rating']);
        }

        $lat = isset($validated['lat']) ? (float) $validated['lat'] : null;
        $lng = isset($validated['lng']) ? (float) $validated['lng'] : null;
        $hasCenter = $lat !== null && $lng !== null;
        $radius = isset($validated['radius_km']) ? (float) $validated['radius_km'] : null;

        if ($sort === 'distance' && ! $hasCenter) {
            $sort = 'newest';
        }

        $distanceMode = $hasCenter && ($sort === 'distance' || $radius !== null);

        if ($distanceMode) {
            $query->whereNotNull('latitude')->whereNotNull('longitude');
        }

        $this->applySort($query, $sort);

        $openNow = $request->boolean('open_now');
        $usesOffset = $openNow
            || isset($validated['page'])
            || $sort !== 'newest'
            || $distanceMode;

        if ($distanceMode) {
            $rows = $query->limit(500)->get()
                ->map(fn (Business $business): array => [
                    'business' => $business,
                    'distance' => $geo->distanceKm($lat, $lng, $business->latitude, $business->longitude),
                ])
                ->filter(fn (array $row): bool => ! $radius || $row['distance'] <= $radius)
                ->filter(fn (array $row): bool => ! $openNow || $row['business']->isOpenNow())
                ->values();

            if ($sort === 'distance') {
                $rows = $rows->sortBy('distance')->values();
            }

            $total = $rows->count();
            $hasMore = $total > $offset + $limit;
            $businesses = $rows->slice($offset, $limit)
                ->map(function (array $row): Business {
                    $row['business']->setAttribute('distance_km', round($row['distance'], 2));

                    return $row['business'];
                })
                ->values();
        } elseif ($openNow) {
            $filtered = $query->limit(500)->get()
                ->filter(fn (Business $business) => $business->isOpenNow())
                ->values();

            $total = $filtered->count();
            $hasMore = $total > $offset + $limit;
            $businesses = $filtered->slice($offset, $limit)->values();
        } elseif ($usesOffset) {
            $total = (clone $query)->count();
            $businesses = $query->offset($offset)->limit($limit + 1)->get();
            $hasMore = $businesses->count() > $limit;
            $businesses = $businesses->take($limit);
        } else {
            $total = (clone $query)->count();

            if (isset($validated['before_id'])) {
                $query->where('id', '<', $validated['before_id']);
            }

            $businesses = $query->limit($limit + 1)->get();
            $hasMore = $businesses->count() > $limit;
            $businesses = $businesses->take($limit);
        }

        // Rows can only carry a distance when the viewer supplied coordinates.
        if ($hasCenter && ! $distanceMode) {
            foreach ($businesses as $business) {
                if ($business->latitude === null || $business->longitude === null) {
                    continue;
                }

                $distance = $geo->distanceKm($lat, $lng, $business->latitude, $business->longitude);

                if ($radius === null || $distance <= $radius) {
                    $business->setAttribute('distance_km', round($distance, 2));
                }
            }
        }

        return response()->json([
            'data' => $businesses
                ->map(fn (Business $business) => (new BusinessResource($business))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'total' => $total,
            'page' => $usesOffset ? $page : 1,
        ]);
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'rating' => $query->orderByDesc('rating')->orderByDesc('id'),
            'name' => $query->orderBy('name')->orderByDesc('id'),
            'price' => $query->orderBy('price_level')->orderByDesc('rating')->orderByDesc('id'),
            'distance' => $query->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
    }

    public function taxonomy(): JsonResponse
    {
        return response()->json(['data' => Business::taxonomy()]);
    }

    public function show(Request $request, Business $business): JsonResponse
    {
        if (! $business->is_active || $business->trashed()) {
            abort(404);
        }

        $business->load([
            'area',
            'diningVenue',
            'vendors' => fn ($query) => $query->withCount('products'),
            'promotions' => fn ($query) => $query->visible()->latest('id'),
            'reviews' => fn ($query) => $query->with('user')->latest('id')->limit(8),
        ]);
        $business->loadCount('reviews');
        $business->loadAvg('reviews', 'rating');
        $business->setAttribute('rating_breakdown', $this->ratingBreakdown($business));

        return response()->json((new BusinessResource($business))->resolve($request));
    }

    public function claim(Request $request, Business $business, AuditLogger $audit): JsonResponse
    {
        if (! $business->is_active || $business->trashed()) {
            abort(404);
        }

        $user = $request->user();

        if ($business->owner_user_id !== null && (int) $business->owner_user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'business' => ['This business has already been claimed.'],
            ]);
        }

        $claimedNow = $business->owner_user_id === null;

        if ($claimedNow) {
            $business->forceFill([
                'owner_user_id' => $user->id,
                'claimed_at' => now(),
            ])->save();

            $audit->log('business.claimed', $user, $business);
        }

        $business->load('area');

        return response()->json([
            'data' => (new BusinessResource($business))->resolve($request),
        ], $claimedNow ? 201 : 200);
    }

    public function update(Request $request, Business $business, AuditLogger $audit): JsonResponse
    {
        if (! $business->is_active || $business->trashed()) {
            abort(404);
        }

        $user = $request->user();

        if ($business->owner_user_id === null) {
            abort(403, 'Claim this business before editing it.');
        }

        if ((int) $business->owner_user_id !== (int) $user->id) {
            abort(403, 'Only the owner of this business can edit it.');
        }

        $validated = $request->validate($this->ownerRules());

        $category = $validated['category'] ?? $business->category;
        $subcategory = array_key_exists('subcategory', $validated)
            ? $validated['subcategory']
            : $business->subcategory;

        if ($subcategory !== null && $subcategory !== '' && ! array_key_exists($subcategory, Business::SUBCATEGORIES[$category] ?? [])) {
            throw ValidationException::withMessages([
                'subcategory' => ['"'.$subcategory.'" is not a subcategory of '.Business::CATEGORY_LABELS[$category].'.'],
            ]);
        }

        if (array_key_exists('subcategory', $validated)) {
            $validated['subcategory'] = $subcategory === '' ? null : $subcategory;
        }

        $min = array_key_exists('price_range_min', $validated)
            ? $validated['price_range_min']
            : $business->price_range_min;
        $max = array_key_exists('price_range_max', $validated)
            ? $validated['price_range_max']
            : $business->price_range_max;

        if ($min !== null && $max !== null && (int) $max < (int) $min) {
            throw ValidationException::withMessages([
                'price_range_max' => ['The maximum price must be at least the minimum price.'],
            ]);
        }

        if (array_key_exists('opening_hours', $validated)) {
            $hours = [];

            foreach (Business::DAY_KEYS as $day) {
                $value = $validated['opening_hours'][$day] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    $hours[$day] = trim($value);
                }
            }

            $validated['opening_hours'] = $hours === [] ? null : $hours;
        }

        foreach (['amenities', 'payment_methods', 'languages'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = $validated[$field] === null
                    ? []
                    : array_values(array_unique($validated[$field]));
            }
        }

        foreach (['photos', 'menu_images', 'tags', 'services', 'highlights', 'awards', 'certifications'] as $field) {
            if (array_key_exists($field, $validated)) {
                $items = $validated[$field] === null ? [] : $validated[$field];
                $validated[$field] = array_values(array_unique(array_filter(
                    array_map(static fn (string $value): string => trim($value), $items),
                    static fn (string $value): bool => $value !== '',
                )));
            }
        }

        $business->fill($validated)->save();

        $audit->log('business.updated', $user, $business, [
            'fields' => array_keys($business->getChanges()),
        ]);

        $business->load('area');

        return response()->json([
            'data' => (new BusinessResource($business))->resolve($request),
        ]);
    }

    /**
     * Fields the business owner may edit. Admin-owned fields — visibility,
     * featuring, verification, rating, slug and linked venue — are deliberately
     * absent, so a crafted payload cannot touch them through this route.
     *
     * @return array<string, mixed>
     */
    private function ownerRules(): array
    {
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'name_local' => ['sometimes', 'nullable', 'string', 'max:160'],
            'category' => ['sometimes', 'required', Rule::in(Business::CATEGORIES)],
            'subcategory' => ['sometimes', 'nullable', 'string', 'max:60'],
            'business_type' => ['sometimes', 'nullable', Rule::in(Business::BUSINESS_TYPES)],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:120'],
            'secondary_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'whatsapp' => ['sometimes', 'nullable', 'string', 'max:64'],
            'line_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'contact_note' => ['sometimes', 'nullable', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:160'],
            'plus_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'directions_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parking_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'area_id' => ['sometimes', 'nullable', 'integer', Rule::exists('areas', 'id')],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'cover_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'price_level' => ['sometimes', 'nullable', 'integer', 'between:1,4'],
            'price_range_min' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'price_range_max' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'average_cost' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:4294967295'],
            'price_note' => ['sometimes', 'nullable', 'string', 'max:160'],
            'payment_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cancellation_policy' => ['sometimes', 'nullable', 'string', 'max:255'],
            'established_year' => ['sometimes', 'nullable', 'integer', 'between:1000,'.(date('Y') + 1)],
            'seating_capacity' => ['sometimes', 'nullable', 'integer', 'between:0,32767'],
            'rooms_count' => ['sometimes', 'nullable', 'integer', 'between:0,32767'],
            'check_in_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'check_out_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'dress_code' => ['sometimes', 'nullable', Rule::in(array_keys(Business::DRESS_CODES))],
            'noise_level' => ['sometimes', 'nullable', Rule::in(array_keys(Business::NOISE_LEVELS))],
            'smoking_policy' => ['sometimes', 'nullable', Rule::in(array_keys(Business::SMOKING_POLICIES))],
            'pet_policy' => ['sometimes', 'nullable', Rule::in(array_keys(Business::PET_POLICIES))],
            'owner_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'hours_note' => ['sometimes', 'nullable', 'string', 'max:160'],
            'timezone' => ['sometimes', 'nullable', 'timezone', 'max:64'],
            'currency' => ['sometimes', 'nullable', Rule::in(array_keys(Business::CURRENCIES))],
            'opening_hours' => ['sometimes', 'nullable', 'array'],
            'opening_hours.*' => ['nullable', 'string', 'max:60'],
            'special_hours' => ['sometimes', 'nullable', 'array'],
            'special_hours.*' => ['nullable', 'string', 'max:120'],
            'amenities' => ['sometimes', 'nullable', 'array'],
            'amenities.*' => ['string', Rule::in(Business::AMENITIES)],
            'payment_methods' => ['sometimes', 'nullable', 'array'],
            'payment_methods.*' => ['string', Rule::in(Business::PAYMENT_METHODS)],
            'languages' => ['sometimes', 'nullable', 'array'],
            'languages.*' => ['string', Rule::in(array_keys(Business::LANGUAGE_LABELS))],
        ];

        foreach (['facebook_url', 'instagram_url', 'tiktok_url', 'telegram_url', 'website_url', 'booking_url', 'menu_url', 'order_url', 'video_url', 'virtual_tour_url'] as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'string', 'max:500'];
        }

        foreach (['photos', 'menu_images', 'tags', 'services', 'highlights', 'awards', 'certifications'] as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'array', 'max:50'];
            $rules[$field.'.*'] = ['string', 'max:2000'];
        }

        return $rules;
    }

    /**
     * @return array<int, int>
     */
    private function ratingBreakdown(Business $business): array
    {
        $counts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

        foreach ($business->reviews()->selectRaw('rating, COUNT(*) AS total')->groupBy('rating')->pluck('total', 'rating') as $rating => $total) {
            $rating = (int) $rating;
            if (isset($counts[$rating])) {
                $counts[$rating] = (int) $total;
            }
        }

        return $counts;
    }
}
