<?php

namespace App\Modules\Economy\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Learning\Models\Course;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Shared\Support\SearchText;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ShopCatalogService;
use App\Modules\Tours\Models\Tour;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Database\Eloquent\Builder;

/**
 * Universal search across the whole Atutu economy. One query reaches jobs,
 * crews, professionals, businesses, products, listings, prices, courses,
 * words, events, stays, tours, bus lines, wellness venues and music artists.
 */
class DiscoveryService
{
    /**
     * @var array<string, array{label: string, group: string}>
     */
    public const TYPES = [
        'job' => ['label' => 'Jobs', 'group' => 'work'],
        'crew' => ['label' => 'Crews', 'group' => 'work'],
        'professional' => ['label' => 'Professionals', 'group' => 'work'],
        'business' => ['label' => 'Businesses', 'group' => 'business'],
        'product' => ['label' => 'Products', 'group' => 'business'],
        'listing' => ['label' => 'Marketplace', 'group' => 'business'],
        'price' => ['label' => 'Market prices', 'group' => 'reference'],
        'course' => ['label' => 'Courses', 'group' => 'learn'],
        'word' => ['label' => 'Dictionary', 'group' => 'reference'],
        'event' => ['label' => 'Events', 'group' => 'places'],
        'stay' => ['label' => 'Stays', 'group' => 'places'],
        'tour' => ['label' => 'Tours', 'group' => 'places'],
        'wellness' => ['label' => 'Wellness', 'group' => 'places'],
        'bus_route' => ['label' => 'Bus lines', 'group' => 'reference'],
        'artist' => ['label' => 'Artists', 'group' => 'creator'],
    ];

    public const GROUPS = [
        'work' => ['label' => 'Work & people', 'types' => ['job', 'crew', 'professional']],
        'business' => ['label' => 'Business & shopping', 'types' => ['business', 'product', 'listing']],
        'learn' => ['label' => 'Learning', 'types' => ['course']],
        'places' => ['label' => 'Places & experiences', 'types' => ['event', 'stay', 'tour', 'wellness']],
        'reference' => ['label' => 'Prices, routes & words', 'types' => ['price', 'bus_route', 'word']],
        'creator' => ['label' => 'Creators', 'types' => ['artist']],
    ];

    public function __construct(
        private readonly ShopCatalogService $shop,
        private readonly MarketPriceService $market,
    ) {}

    /**
     * @param  list<string>  $types
     * @return array{groups: list<array<string, mixed>>, total: int, types: list<string>, term: string, limit: int}
     */
    public function search(string $term, array $types, int $limit = 5): array
    {
        $term = trim($term);
        $limit = max(1, min(10, $limit));

        $types = array_values(array_filter(
            array_unique($types),
            fn ($type): bool => is_string($type) && isset(self::TYPES[$type]),
        ));

        if ($types === []) {
            $types = array_keys(self::TYPES);
        }

        $groups = [];
        $total = 0;

        foreach ($types as $type) {
            $items = $this->itemsFor($type, $term, $limit);

            if ($items === []) {
                continue;
            }

            $groups[] = [
                'type' => $type,
                'label' => self::TYPES[$type]['label'],
                'group' => self::TYPES[$type]['group'],
                'count' => count($items),
                'items' => $items,
            ];
            $total += count($items);
        }

        return [
            'groups' => $groups,
            'total' => $total,
            'types' => $types,
            'term' => $term,
            'limit' => $limit,
        ];
    }

    /**
     * Searchable groups and types, used by the client to render filter chips.
     *
     * @return list<array{key: string, label: string, types: list<array{type: string, label: string}>}>
     */
    public function catalog(): array
    {
        return collect(self::GROUPS)
            ->map(fn (array $group, string $key): array => [
                'key' => $key,
                'label' => $group['label'],
                'types' => collect($group['types'])
                    ->map(fn (string $type): array => [
                        'type' => $type,
                        'label' => self::TYPES[$type]['label'],
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function resolveTypes(?string $types, ?string $group): array
    {
        if ($types !== null && trim($types) !== '') {
            $resolved = collect(explode(',', $types))
                ->map(fn (string $type): string => strtolower(trim($type)))
                ->filter(fn (string $type): bool => isset(self::TYPES[$type]))
                ->unique()
                ->values()
                ->all();

            if ($resolved !== []) {
                return $resolved;
            }
        }

        if ($group !== null && isset(self::GROUPS[$group])) {
            return self::GROUPS[$group]['types'];
        }

        return array_keys(self::TYPES);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function itemsFor(string $type, string $term, int $limit): array
    {
        $like = $this->like($term);

        return match ($type) {
            'job' => $this->jobs($like, $limit),
            'crew' => $this->crews($like, $limit),
            'professional' => $this->professionals($like, $limit),
            'business' => $this->businesses($like, $limit),
            'product' => $this->products($like, $limit),
            'listing' => $this->listings($like, $limit),
            'price' => $this->prices($term, $limit),
            'course' => $this->courses($like, $limit),
            'word' => $this->words($term, $limit),
            'event' => $this->events($like, $limit),
            'stay' => $this->stays($like, $limit),
            'tour' => $this->tours($like, $limit),
            'wellness' => $this->wellness($like, $limit),
            'bus_route' => $this->busRoutes($term, $limit),
            'artist' => $this->artists($like, $limit),
            default => [],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jobs(string $like, int $limit): array
    {
        return JobPosting::query()
            ->visible()
            ->where(function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->orWhere('location', 'like', $like)
                    ->orWhere('category', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (JobPosting $job): array => $this->item(
                'job',
                $job->id,
                $job->title,
                $job->company,
                array_values(array_filter([
                    $job->location,
                    $job->employment_type ? $this->label($job->employment_type) : null,
                    $job->is_remote ? 'Remote' : null,
                ])),
                $job->salary_min === null ? null : (int) $job->salary_min,
                $job->currency,
                null,
                $job->isFeaturedNow() ? 'Featured' : null,
                slug: $job->slug,
                amountMax: $job->salary_max === null ? null : (int) $job->salary_max,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function crews(string $like, int $limit): array
    {
        return JobTeam::query()
            ->public()
            ->withCount('activeMembers')
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('profession', 'like', $like)
                    ->orWhere('headline', 'like', $like)
                    ->orWhere('city', 'like', $like);
            })
            ->orderByDesc('is_verified')
            ->orderByDesc('rating_avg')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (JobTeam $crew): array => $this->item(
                'crew',
                $crew->id,
                $crew->name,
                trim(implode(' · ', array_filter([$this->label($crew->profession), $crew->city]))),
                array_values(array_filter([
                    $crew->active_members_count.' members',
                    $crew->completed_engagements > 0 ? $crew->completed_engagements.' jobs done' : null,
                    $crew->rating_avg > 0 ? number_format((float) $crew->rating_avg, 1).' ★' : null,
                ])),
                null,
                $crew->currency,
                null,
                $crew->is_verified ? 'Verified' : null,
                slug: $crew->slug,
                rating: (float) $crew->rating_avg,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function professionals(string $like, int $limit): array
    {
        return HireProfile::query()
            ->approved()
            ->with(['user', 'professionDefinition'])
            ->where(function (Builder $query) use ($like): void {
                $query->where('profession', 'like', $like)
                    ->orWhere('headline', 'like', $like)
                    ->orWhere('bio', 'like', $like)
                    ->orWhere('business_name', 'like', $like);
            })
            ->orderByDesc('is_online')
            ->orderByDesc('rating_avg')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function (HireProfile $profile): array {
                // Never surface a member's phone number in public search: fall
                // back through name, username and business name instead.
                $name = $profile->user?->name
                    ?: ($profile->user?->username ? '@'.$profile->user->username : null)
                    ?: $profile->business_name
                    ?: 'Atutu professional';

                return $this->item(
                    'professional',
                    $profile->id,
                    $name,
                    $profile->professionDefinition?->name ?? $this->label($profile->profession),
                    array_values(array_filter([
                        $profile->headline,
                        $profile->base_address,
                        $profile->rating_avg > 0 ? number_format((float) $profile->rating_avg, 1).' ★' : null,
                    ])),
                    $profile->hourly_rate === null ? null : (int) $profile->hourly_rate,
                    $profile->currency,
                    $profile->user?->avatar_url,
                    $profile->is_online ? 'Online' : null,
                    rating: (float) $profile->rating_avg,
                );
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function businesses(string $like, int $limit): array
    {
        return Business::query()
            ->active()
            ->search(trim($like, '%'))
            ->orderByDesc('is_featured')
            ->orderByDesc('rating')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Business $business): array => $this->item(
                'business',
                $business->id,
                $business->name,
                $this->label($business->category),
                array_values(array_filter([$business->address, $business->rating > 0 ? number_format((float) $business->rating, 1).' ★' : null])),
                null,
                null,
                $business->logo_url,
                $business->is_featured ? 'Featured' : null,
                slug: $business->slug,
                rating: (float) $business->rating,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function products(string $like, int $limit): array
    {
        return $this->shop->visibleProducts()
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('brand', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Product $product): array => $this->item(
                'product',
                $product->id,
                $product->name,
                $product->vendor?->name ?? $this->label($product->product_type),
                array_values(array_filter([
                    $product->vendor?->name,
                    $product->product_type !== Product::TYPE_PHYSICAL ? $this->label($product->product_type) : null,
                    $product->isOnSale() ? 'On sale' : null,
                ])),
                $product->effectivePrice(),
                $product->currency,
                $product->image_url,
                $product->isOnSale() ? 'Sale' : null,
                slug: $product->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listings(string $like, int $limit): array
    {
        return MarketplaceListing::query()
            ->visible()
            ->where(function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('location', 'like', $like)
                    ->orWhere('brand', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (MarketplaceListing $listing): array => $this->item(
                'listing',
                $listing->id,
                $listing->title,
                trim(implode(' · ', array_filter([$this->label($listing->category), $listing->location]))),
                array_values(array_filter([
                    $listing->condition ? $this->label($listing->condition) : null,
                    $listing->listing_type === MarketplaceListing::TYPE_WANTED ? 'Wanted' : null,
                ])),
                $listing->price_type === MarketplaceListing::PRICE_FIXED && $listing->price !== null ? (int) $listing->price : null,
                $listing->currency,
                null,
                $listing->is_featured ? 'Featured' : null,
                slug: $listing->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * Market price rows are looked up by their own scope so the mini app and
     * universal search agree on what a term matches; the card is built by the
     * price service so the amount shown here is the same quote the price app
     * publishes, not a second guess at it.
     *
     * @return list<array<string, mixed>>
     */
    private function prices(string $term, int $limit): array
    {
        $items = MarketPriceItem::query()
            ->active()
            ->with('category')
            ->search($term)
            ->orderByDesc('is_featured')
            ->orderBy('position')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        return collect($this->market->cardsFor($items))
            ->map(function (array $card): array {
                $change = (float) ($card['change_percent'] ?? 0);

                return $this->item(
                    'price',
                    (int) $card['id'],
                    (string) $card['name'],
                    $card['category']['label'] ?? null,
                    array_values(array_filter([
                        $card['unit'] ?? null,
                        $card['price'] === null
                            ? 'No price reported yet'
                            : ($change > 0 ? '+'.number_format($change, 1).'% this week' : ($change < 0 ? number_format($change, 1).'% this week' : 'Steady this week')),
                        $card['shop_count'] > 0 ? $card['shop_count'].' shops' : null,
                    ])),
                    $card['price'] === null ? null : (int) $card['price'],
                    $card['currency'],
                    $card['image_url'],
                    $card['is_featured'] ? 'Featured' : null,
                    slug: (string) $card['slug'],
                );
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function words(string $term, int $limit): array
    {
        return DictionaryEntry::query()
            ->search($term)
            ->orderByDesc('is_featured')
            ->orderByDesc('frequency')
            ->orderBy('word')
            ->limit($limit)
            ->get()
            ->map(fn (DictionaryEntry $entry): array => $this->item(
                'word',
                $entry->id,
                $entry->word,
                $entry->myanmar,
                array_values(array_filter([
                    $entry->part_of_speech ? $this->label($entry->part_of_speech) : null,
                    $entry->pronunciation,
                    $entry->category ? (DictionaryEntry::CATEGORIES[$entry->category] ?? $this->label($entry->category)) : null,
                ])),
                null,
                null,
                null,
                $entry->is_featured ? 'Featured' : null,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function busRoutes(string $term, int $limit): array
    {
        return BusRoute::query()
            ->active()
            ->search($term)
            ->ordered()
            ->limit($limit)
            ->get()
            ->map(function (BusRoute $route): array {
                $stops = count($route->stopList());

                return $this->item(
                    'bus_route',
                    $route->id,
                    'Line '.$route->line_number,
                    trim(($route->origin ?? '').' → '.($route->destination ?? '')),
                    array_values(array_filter([
                        $route->fare !== null ? number_format((int) $route->fare).' Ks fare' : 'Fare varies',
                        $stops > 0 ? $stops.' stops' : null,
                        $route->service_start && $route->service_end ? $route->service_start.'–'.$route->service_end : null,
                    ])),
                    $route->fare === null ? null : (int) $route->fare,
                    'MMK',
                    null,
                    null,
                );
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function courses(string $like, int $limit): array
    {
        return Course::query()
            ->published()
            ->where(function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('subtitle', 'like', $like)
                    ->orWhere('category', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('rating_avg')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Course $course): array => $this->item(
                'course',
                $course->id,
                $course->title,
                $course->subtitle ?? $this->label($course->category),
                array_values(array_filter([
                    $course->level ? $this->label($course->level) : null,
                    $course->rating_avg > 0 ? number_format((float) $course->rating_avg, 1).' ★' : null,
                    $course->lessons_count > 0 ? $course->lessons_count.' lessons' : null,
                ])),
                (int) $course->price,
                $course->currency,
                $course->thumbnail_url,
                (int) $course->price === 0 ? 'Free' : null,
                slug: $course->slug,
                rating: (float) $course->rating_avg,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(string $like, int $limit): array
    {
        return BookingEvent::query()
            ->published()
            ->upcoming()
            ->where(function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('venue_name', 'like', $like)
                    ->orWhere('city', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderBy('starts_at')
            ->limit($limit)
            ->get()
            ->map(fn (BookingEvent $event): array => $this->item(
                'event',
                $event->id,
                $event->title,
                trim(implode(' · ', array_filter([$event->venue_name, $event->city]))),
                array_values(array_filter([
                    optional($event->starts_at)->format('M j, Y'),
                    $event->category ? $this->label($event->category) : null,
                ])),
                null,
                $event->currency,
                $event->cover_image_url,
                $event->is_featured ? 'Featured' : null,
                slug: $event->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stays(string $like, int $limit): array
    {
        return BookingProperty::query()
            ->published()
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('address', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('rating_avg')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (BookingProperty $property): array => $this->item(
                'stay',
                $property->id,
                $property->name,
                trim(implode(' · ', array_filter([$this->label($property->type), $property->city]))),
                array_values(array_filter([
                    $property->rating_avg > 0 ? number_format((float) $property->rating_avg, 1).' ★' : null,
                    $property->amenities ? count((array) $property->amenities).' amenities' : null,
                ])),
                $property->min_price === null ? null : (int) $property->min_price,
                $property->currency,
                $property->cover_image_url,
                $property->is_featured ? 'Featured' : null,
                slug: $property->slug,
                rating: (float) $property->rating_avg,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tours(string $like, int $limit): array
    {
        return Tour::query()
            ->published()
            ->where(function (Builder $query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('summary', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Tour $tour): array => $this->item(
                'tour',
                $tour->id,
                $tour->title,
                trim(implode(' · ', array_filter([$this->label($tour->category), $tour->city]))),
                array_values(array_filter([
                    $tour->duration_minutes > 0 ? round($tour->duration_minutes / 60, 1).' hours' : null,
                    $tour->operator_name,
                ])),
                (int) $tour->base_price,
                $tour->currency,
                $tour->cover_image_url,
                $tour->is_featured ? 'Featured' : null,
                slug: $tour->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function wellness(string $like, int $limit): array
    {
        return WellnessVenue::query()
            ->published()
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('type', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('address', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (WellnessVenue $venue): array => $this->item(
                'wellness',
                $venue->id,
                $venue->name,
                trim(implode(' · ', array_filter([$this->label($venue->type), $venue->city]))),
                array_values(array_filter([$venue->address])),
                null,
                $venue->currency,
                $venue->cover_image_url,
                $venue->is_featured ? 'Featured' : null,
                slug: $venue->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function artists(string $like, int $limit): array
    {
        return Vendor::query()
            ->where('status', Vendor::STATUS_ACTIVE)
            ->where('vendor_type', Vendor::TYPE_ARTIST)
            ->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('artist_genre', 'like', $like)
                    ->orWhere('city', 'like', $like);
            })
            ->orderByDesc('is_featured')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Vendor $artist): array => $this->item(
                'artist',
                $artist->id,
                $artist->name,
                $artist->artist_genre ? $this->label($artist->artist_genre) : 'Music artist',
                array_values(array_filter([$artist->city, $artist->is_verified ? 'Verified' : null])),
                null,
                null,
                $artist->logo_url,
                $artist->artist_verified_at !== null ? 'Verified' : null,
                slug: $artist->slug,
            ))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $meta
     * @return array<string, mixed>
     */
    private function item(
        string $type,
        int $id,
        string $title,
        ?string $subtitle,
        array $meta,
        ?int $amount,
        ?string $currency,
        ?string $imageUrl,
        ?string $badge,
        ?string $slug = null,
        ?int $amountMax = null,
        ?float $rating = null,
    ): array {
        return [
            'type' => $type,
            'id' => $id,
            'slug' => $slug,
            'title' => $title,
            'subtitle' => $subtitle,
            'meta' => array_values(array_filter($meta, fn ($value): bool => $value !== null && $value !== '')),
            'amount' => $amount,
            'amount_max' => $amountMax,
            'currency' => $currency,
            'image_url' => $imageUrl,
            'badge' => $badge,
            'rating' => $rating,
        ];
    }

    private function like(string $term): string
    {
        return SearchText::like($term);
    }

    private function label(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return ucwords(str_replace(['_', '-'], ' ', $value));
    }
}
