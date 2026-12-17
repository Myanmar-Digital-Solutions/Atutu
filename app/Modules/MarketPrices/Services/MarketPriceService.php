<?php

namespace App\Modules\MarketPrices\Services;

use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MarketPriceService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly RelatedContentService $related,
    ) {}

    public const SORTS = ['name', 'price_low', 'price_high', 'change', 'updated'];

    /**
     * @return list<array{key: string, name: string, myanmar: string, latitude: float, longitude: float}>
     */
    public function regions(): array
    {
        return array_map(fn (array $region) => [
            'key' => (string) $region['key'],
            'name' => (string) $region['name'],
            'myanmar' => (string) $region['myanmar'],
            'latitude' => (float) $region['latitude'],
            'longitude' => (float) $region['longitude'],
        ], (array) config('market_prices.regions', []));
    }

    /**
     * @return array{key: string, name: string, myanmar: string, latitude: float, longitude: float}
     */
    public function region(string $key): array
    {
        $regions = $this->regions();

        foreach ($regions as $region) {
            if ($region['key'] === $key) {
                return $region;
            }
        }

        return $regions[0];
    }

    public function resolveRegion(?string $key): string
    {
        $key = trim((string) $key);

        if ($key !== '' && collect($this->regions())->contains(fn (array $region) => $region['key'] === $key)) {
            return $key;
        }

        return $this->resolveRegionKey((string) config('market_prices.default_region', 'yangon'));
    }

    private function resolveRegionKey(string $key): string
    {
        $regions = $this->regions();

        foreach ($regions as $region) {
            if ($region['key'] === $key) {
                return $key;
            }
        }

        return $regions[0]['key'];
    }

    public function currency(): string
    {
        return (string) config('market_prices.currency', 'MMK');
    }

    /**
     * @return Collection<int, MarketPriceCategory>
     */
    public function categories(): Collection
    {
        return MarketPriceCategory::query()
            ->active()
            ->orderBy('position')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(?User $user = null, ?string $regionKey = null): array
    {
        $region = $this->resolveRegion($regionKey);
        $categories = MarketPriceCategory::query()
            ->active()
            ->withCount(['items' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        $items = MarketPriceItem::query()->active()->get();
        $latest = $this->latestMap($items->pluck('id')->all(), $region);
        $cards = $items->map(fn (MarketPriceItem $item) => $this->card($item, $latest[$item->id] ?? null));

        $featured = $cards
            ->filter(fn (array $card) => $card['is_featured'])
            ->sortBy([['price', 'asc']])
            ->take(6)
            ->map(fn (array $card) => $this->publicCard($card))
            ->values();

        $movers = $cards
            ->filter(fn (array $card) => $card['price'] !== null && abs((float) $card['change_percent']) > 0.05)
            ->sortByDesc(fn (array $card) => abs((float) $card['change_percent']))
            ->take(6)
            ->map(fn (array $card) => $this->publicCard($card))
            ->values();

        $today = CarbonImmutable::today()->toDateString();

        return [
            'currency' => $this->currency(),
            'region' => $this->region($region),
            'regions' => $this->regions(),
            'categories' => $categories->map(fn (MarketPriceCategory $category) => [
                'key' => $category->slug,
                'label' => $category->name,
                'label_myanmar' => $category->name_myanmar,
                'icon' => $category->icon,
                'color' => $category->color,
                'count' => (int) $category->items_count,
            ])->values()->all(),
            'featured' => $featured->all(),
            'movers' => $movers->all(),
            'stats' => [
                'items' => $items->count(),
                'categories' => $categories->count(),
                'quotes' => MarketPriceQuote::query()->approved()->count(),
                'pending' => MarketPriceQuote::query()->pending()->count(),
                'reports_today' => MarketPriceQuote::query()
                    ->where('source', MarketPriceQuote::SOURCE_USER)
                    ->whereDate('created_at', $today)
                    ->count(),
                'alerts' => MarketPriceAlert::query()->active()->count(),
                'updated_at' => MarketPriceQuote::query()->approved()->max('recorded_on'),
            ],
            'policy' => $this->policy(),
            'alerts_enabled' => (bool) config('market_prices.alerts_enabled', true),
            'signed_in' => $user !== null,
        ];
    }

    /**
     * @param  array{q?: string, category?: string, region?: string, sort?: string, page?: int, limit?: int}  $filters
     * @return array<string, mixed>
     */
    public function paginateItems(array $filters): array
    {
        $region = $this->resolveRegion($filters['region'] ?? null);
        $search = trim((string) ($filters['q'] ?? ''));
        $category = trim((string) ($filters['category'] ?? ''));
        $sort = in_array($filters['sort'] ?? '', self::SORTS, true) ? (string) $filters['sort'] : 'featured';

        $items = MarketPriceItem::query()
            ->active()
            ->with('category')
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($category !== '', fn ($query) => $query->whereHas(
                'category',
                fn ($query) => $query->where('slug', $category),
            ))
            ->get();

        $limit = max(1, min(50, (int) ($filters['limit'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        // The default and name orders depend only on catalogue columns, so the
        // page can be cut from the item list before quotes are read; quoting
        // every active item just to show twenty was the bulk of this endpoint's
        // work. Price, change and updated orders are quote-derived and still
        // need the whole candidate set to rank.
        if ($sort === 'featured' || $sort === 'name') {
            $items = $sort === 'name'
                ? $items->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                : $items->sortBy([
                    fn (MarketPriceItem $item): int => $item->is_featured ? 0 : 1,
                    fn (MarketPriceItem $item): int => $item->category?->position ?? 999,
                    fn (MarketPriceItem $item): int => (int) $item->position,
                    fn (MarketPriceItem $item): string => (string) $item->name,
                ]);

            $total = $items->count();
            $pageItems = $items->slice(($page - 1) * $limit, $limit)->values();
            $latest = $this->latestMap($pageItems->pluck('id')->all(), $region);
            $data = $pageItems
                ->map(fn (MarketPriceItem $item): array => $this->publicCard($this->card($item, $latest[$item->id] ?? null)))
                ->values()
                ->all();
            $returned = count($data);
        } else {
            $latest = $this->latestMap($items->pluck('id')->all(), $region);
            $cards = $items->map(fn (MarketPriceItem $item) => $this->card($item, $latest[$item->id] ?? null));

            $cards = match ($sort) {
                'price_low' => $cards->sortBy(fn (array $card) => $card['price'] ?? PHP_INT_MAX),
                'price_high' => $cards->sortByDesc(fn (array $card) => $card['price'] ?? -1),
                'change' => $cards->sortByDesc(fn (array $card) => abs((float) $card['change_percent'])),
                default => $cards->sortByDesc(fn (array $card) => $card['updated_on'] ?? ''),
            };

            $total = $cards->count();
            $data = $cards
                ->slice(($page - 1) * $limit, $limit)
                ->map(fn (array $card) => $this->publicCard($card))
                ->values()
                ->all();
            $returned = count($data);
        }

        return [
            'filters' => [
                'q' => $search,
                'category' => $category,
                'region' => $region,
                'sort' => $sort,
            ],
            'data' => $data,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'returned' => $returned,
                'has_more' => $page * $limit < $total,
                'currency' => $this->currency(),
                'region' => $this->region($region),
            ],
        ];
    }

    /**
     * @param  array{region?: string, days?: int, latitude?: float, longitude?: float, user?: User|null}  $options
     * @return array<string, mixed>
     */
    public function itemDetail(MarketPriceItem $item, array $options = []): array
    {
        $item->loadMissing('category');
        $region = $this->resolveRegion($options['region'] ?? null);
        $days = $this->clampDays($options['days'] ?? null);
        $user = $options['user'] ?? null;
        $latest = $this->latestMap([$item->id], $region)[$item->id] ?? null;
        $history = $this->historySeries($item, $region, $days);
        $alerts = $user instanceof User
            ? $item->alerts()
                ->where('user_id', $user->id)
                ->whereIn('region', [$region, MarketPriceAlert::REGION_ALL])
                ->get()
            : collect();

        $nearby = null;
        $latitude = isset($options['latitude']) && is_numeric($options['latitude']) ? (float) $options['latitude'] : null;
        $longitude = isset($options['longitude']) && is_numeric($options['longitude']) ? (float) $options['longitude'] : null;

        if ($latitude !== null && $longitude !== null) {
            $nearby = $this->nearbyForItem(
                $item,
                $latitude,
                $longitude,
                (int) ($options['radius_km'] ?? config('market_prices.nearby_radius_km', 5)),
            );
        }

        return [
            'item' => $this->itemPayload($item),
            'region' => $this->region($region),
            'regions' => $this->regionComparison($item, $region),
            'latest' => $latest,
            'history' => $history,
            'stats' => $this->historyStats($history),
            'nearby' => $nearby,
            'related' => $this->related->forItem($item, $latest['price'] ?? null, $latitude, $longitude),
            'alert' => $alerts->first(),
            'alerts' => $alerts->values(),
            'policy' => $this->policy(),
            'alerts_enabled' => (bool) config('market_prices.alerts_enabled', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function itemHistory(MarketPriceItem $item, ?string $regionKey, ?int $days): array
    {
        $region = $this->resolveRegion($regionKey);
        $days = $this->clampDays($days);
        $history = $this->historySeries($item, $region, $days);

        return [
            'item' => $this->itemPayload($item),
            'region' => $this->region($region),
            'days' => $days,
            'history' => $history,
            'stats' => $this->historyStats($history),
            'currency' => $this->currency(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function nearby(float $latitude, float $longitude, ?int $radiusKm, ?MarketPriceItem $item = null): array
    {
        $radius = max(1, min((int) config('market_prices.max_nearby_radius_km', 50), (int) ($radiusKm ?? config('market_prices.nearby_radius_km', 5))));
        $since = CarbonImmutable::today()->subDays(30)->toDateString();

        $quotes = MarketPriceQuote::query()
            ->approved()
            ->when($item !== null, fn ($query) => $query->where('item_id', $item->id))
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('recorded_on', '>=', $since)
            ->with(['item.category', 'business:id,name,slug,category,logo_url'])
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->get();

        $latest = [];

        foreach ($quotes as $quote) {
            $key = $quote->item_id.'|'.mb_strtolower((string) $quote->shop_name);
            $latest[$key] ??= $quote;
        }

        $rows = collect($latest)
            ->map(function (MarketPriceQuote $quote) use ($latitude, $longitude): array {
                $distance = $this->distanceKm($latitude, $longitude, (float) $quote->latitude, (float) $quote->longitude);
                $item = $quote->item;

                return [
                    'id' => $quote->id,
                    'item' => $item === null ? null : $this->itemPayload($item),
                    'shop_name' => $quote->shop_name,
                    'business' => $this->businessPayload($quote),
                    'price' => (int) $quote->price,
                    'currency' => $this->currency(),
                    'region' => $quote->region,
                    'latitude' => (float) $quote->latitude,
                    'longitude' => (float) $quote->longitude,
                    'distance_km' => round($distance, 2),
                    'recorded_on' => $quote->recorded_on?->toDateString(),
                    'source' => $quote->source,
                    'source_label' => $quote->sourceLabel(),
                ];
            })
            ->filter(fn (array $row) => $row['distance_km'] <= $radius)
            ->sortBy('distance_km')
            ->take(50)
            ->values();

        return [
            'filters' => [
                'latitude' => round($latitude, 5),
                'longitude' => round($longitude, 5),
                'radius_km' => $radius,
                'item' => $item?->slug,
            ],
            'data' => $rows->all(),
            'meta' => [
                'returned' => $rows->count(),
                'currency' => $this->currency(),
            ],
        ];
    }

    /**
     * @param  array{price: int, region?: string, shop_name?: string, latitude?: float|null, longitude?: float|null, note?: string|null}  $data
     */
    public function submitReport(User $user, MarketPriceItem $item, array $data): MarketPriceQuote
    {
        $region = $this->resolveRegion($data['region'] ?? null);
        $status = (bool) config('market_prices.require_approval', true)
            ? MarketPriceQuote::STATUS_PENDING
            : MarketPriceQuote::STATUS_APPROVED;

        $quote = MarketPriceQuote::query()->create([
            'item_id' => $item->id,
            'region' => $region,
            'price' => (int) $data['price'],
            'shop_name' => $this->cleanShopName($data['shop_name'] ?? null),
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'source' => MarketPriceQuote::SOURCE_USER,
            'status' => $status,
            'submitted_by' => $user->id,
            'reviewed_by' => $status === MarketPriceQuote::STATUS_APPROVED ? $user->id : null,
            'reviewed_at' => $status === MarketPriceQuote::STATUS_APPROVED ? now() : null,
            'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            'recorded_on' => CarbonImmutable::today()->toDateString(),
        ]);

        if ($quote->status === MarketPriceQuote::STATUS_APPROVED) {
            $this->notifyAlerts($item, $region);
        }

        return $quote;
    }

    /**
     * Admin-entered or imported quote. Published immediately.
     *
     * @param  array{item_id: int, region: string, price: int, shop_name?: string|null, latitude?: float|null, longitude?: float|null, note?: string|null, recorded_on?: string|null, source?: string}  $data
     */
    public function recordQuote(array $data, ?User $admin = null): MarketPriceQuote
    {
        $quote = MarketPriceQuote::query()->create([
            'item_id' => (int) $data['item_id'],
            'region' => $this->resolveRegion($data['region'] ?? null),
            'price' => (int) $data['price'],
            'shop_name' => $this->cleanShopName($data['shop_name'] ?? null),
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'source' => $data['source'] ?? MarketPriceQuote::SOURCE_ADMIN,
            'status' => MarketPriceQuote::STATUS_APPROVED,
            'reviewed_by' => $admin?->id,
            'reviewed_at' => now(),
            'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            'recorded_on' => $data['recorded_on'] ?? CarbonImmutable::today()->toDateString(),
        ]);

        $quote->loadMissing('item');

        if ($quote->item !== null) {
            $this->notifyAlerts($quote->item, $quote->region);
        }

        return $quote;
    }

    public function approve(MarketPriceQuote $quote, User $admin): MarketPriceQuote
    {
        $quote->forceFill([
            'status' => MarketPriceQuote::STATUS_APPROVED,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
        ])->save();

        $quote->loadMissing('item');

        if ($quote->item !== null) {
            $this->notifyAlerts($quote->item, $quote->region);
        }

        return $quote->refresh();
    }

    public function reject(MarketPriceQuote $quote, User $admin, ?string $reason = null): MarketPriceQuote
    {
        $quote->forceFill([
            'status' => MarketPriceQuote::STATUS_REJECTED,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason === null ? null : mb_substr(trim($reason), 0, 255),
        ])->save();

        return $quote->refresh();
    }

    /**
     * @return Collection<int, MarketPriceAlert>
     */
    public function alertsFor(User $user): Collection
    {
        $alerts = MarketPriceAlert::query()
            ->where('user_id', $user->id)
            ->with('item.category')
            ->orderByDesc('updated_at')
            ->get();

        $itemIds = $alerts->pluck('item_id')->unique()->values()->all();
        $latestCache = [];

        foreach ($alerts as $alert) {
            $region = $alert->region === MarketPriceAlert::REGION_ALL
                ? $this->resolveRegion(null)
                : $this->resolveRegion($alert->region);
            $latestCache[$region] ??= $this->latestMap($itemIds, $region);
            $card = $latestCache[$region][$alert->item_id] ?? null;

            $alert->setAttribute('current_price', $card['price'] ?? null);
            $alert->setAttribute('current_change_percent', $card['change_percent'] ?? 0);
            $alert->setAttribute('updated_on', $card['updated_on'] ?? null);
            $alert->setAttribute('region_name', $this->region($region)['name']);
        }

        return $alerts;
    }

    /**
     * @param  array{region?: string, direction?: string, threshold_percent?: int}  $data
     */
    public function saveAlert(User $user, MarketPriceItem $item, array $data): MarketPriceAlert
    {
        $region = $data['region'] ?? MarketPriceAlert::REGION_ALL;
        $region = $region === MarketPriceAlert::REGION_ALL ? $region : $this->resolveRegion($region);
        $direction = in_array($data['direction'] ?? '', [
            MarketPriceAlert::DIRECTION_ANY,
            MarketPriceAlert::DIRECTION_UP,
            MarketPriceAlert::DIRECTION_DOWN,
        ], true) ? (string) $data['direction'] : MarketPriceAlert::DIRECTION_ANY;

        $alert = MarketPriceAlert::query()->updateOrCreate(
            ['user_id' => $user->id, 'item_id' => $item->id, 'region' => $region],
            [
                'direction' => $direction,
                'threshold_percent' => max(0, min(100, (int) ($data['threshold_percent'] ?? 0))),
                'is_active' => true,
            ],
        );

        return $alert->load('item.category');
    }

    /**
     * @return array<string, int|bool|string>
     */
    public function policy(): array
    {
        return [
            'report_min' => (int) config('market_prices.report_min', 50),
            'report_max' => (int) config('market_prices.report_max', 50000000),
            'nearby_radius_km' => (int) config('market_prices.nearby_radius_km', 5),
            'max_nearby_radius_km' => (int) config('market_prices.max_nearby_radius_km', 50),
            'history_days' => (int) config('market_prices.history_days', 30),
            'max_history_days' => (int) config('market_prices.max_history_days', 180),
            'require_approval' => (bool) config('market_prices.require_approval', true),
            'currency' => $this->currency(),
        ];
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, array<string, mixed>>
     */
    public function latestMap(array $itemIds, string $region): array
    {
        if ($itemIds === []) {
            return [];
        }

        // The aggregate only reads the newest date and the date before it, so rank
        // dates per item and fetch those two instead of the whole quote history.
        $quotes = MarketPriceQuote::query()
            ->fromSub(
                MarketPriceQuote::query()
                    ->select(['id', 'item_id', 'price', 'recorded_on', 'source'])
                    ->selectRaw('dense_rank() over (partition by item_id order by recorded_on desc) as recorded_date_rank')
                    ->approved()
                    ->whereIn('item_id', $itemIds)
                    ->where('region', $region),
                'ranked_quotes',
            )
            ->where('recorded_date_rank', '<=', 2)
            ->orderBy('item_id')
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->get();

        $map = [];

        foreach ($quotes->groupBy('item_id') as $itemId => $rows) {
            $aggregate = $this->aggregateFromRows($rows);

            if ($aggregate !== null) {
                $map[(int) $itemId] = $aggregate;
            }
        }

        return $map;
    }

    /**
     * Priced cards for a handful of items in one quote read, for the surfaces that
     * show a few items at a time — a camera scan, a suggestion row — instead of the
     * whole catalogue the list endpoint paginates.
     *
     * @param  iterable<MarketPriceItem>  $items
     * @return list<array<string, mixed>>
     */
    public function cardsFor(iterable $items, ?string $regionKey = null): array
    {
        $items = collect($items)->values();
        $region = $this->resolveRegion($regionKey);
        $latest = $this->latestMap($items->pluck('id')->map(static fn ($id) => (int) $id)->all(), $region);

        return $items
            ->map(fn (MarketPriceItem $item): array => $this->publicCard(
                $this->card($item, $latest[$item->id] ?? null),
            ))
            ->all();
    }

    /**
     * @param  Collection<int, MarketPriceQuote>|iterable<MarketPriceQuote>  $rows  newest first
     * @return array<string, mixed>|null
     */
    private function aggregateFromRows(iterable $rows): ?array
    {
        $rows = collect($rows)->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $latestDate = $rows[0]->recorded_on?->toDateString();

        if ($latestDate === null) {
            return null;
        }

        $latest = $rows->filter(fn (MarketPriceQuote $quote) => $quote->recorded_on?->toDateString() === $latestDate);
        $previousDate = $rows
            ->first(fn (MarketPriceQuote $quote) => $quote->recorded_on !== null
                && $quote->recorded_on->toDateString() < $latestDate)
            ?->recorded_on?->toDateString();
        $previous = $previousDate === null
            ? collect()
            : $rows->filter(fn (MarketPriceQuote $quote) => $quote->recorded_on?->toDateString() === $previousDate);

        $average = fn (Collection $collection) => $collection->isEmpty()
            ? null
            : (int) round($collection->avg(fn (MarketPriceQuote $quote) => (int) $quote->price));

        $price = $average($latest);
        $previousPrice = $average($previous);

        if ($price === null) {
            return null;
        }

        $change = $previousPrice === null ? 0 : $price - $previousPrice;
        $changePercent = $previousPrice === null || $previousPrice === 0
            ? 0.0
            : round(($change / $previousPrice) * 100, 1);

        return [
            'price' => $price,
            'previous_price' => $previousPrice,
            'change' => $change,
            'change_percent' => $changePercent,
            'min' => (int) $latest->min(fn (MarketPriceQuote $quote) => (int) $quote->price),
            'max' => (int) $latest->max(fn (MarketPriceQuote $quote) => (int) $quote->price),
            'shop_count' => $latest->count(),
            'updated_on' => $latestDate,
            'source' => $latest[0]->source,
            'source_label' => $latest[0]->sourceLabel(),
            'latest_quote_id' => (int) $latest->max('id'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function card(MarketPriceItem $item, ?array $latest): array
    {
        $category = $item->category;

        return [
            'id' => $item->id,
            'slug' => $item->slug,
            'name' => $item->name,
            'name_mm' => $item->name_myanmar,
            'unit' => $item->unit,
            'unit_mm' => $item->unit_myanmar,
            'is_featured' => (bool) $item->is_featured,
            'image_url' => $item->image_url,
            'category' => $category === null ? null : [
                'key' => $category->slug,
                'label' => $category->name,
                'label_mm' => $category->name_myanmar,
                'icon' => $category->icon,
                'color' => $category->color,
            ],
            'price' => $latest['price'] ?? null,
            'previous_price' => $latest['previous_price'] ?? null,
            'change' => $latest['change'] ?? 0,
            'change_percent' => $latest['change_percent'] ?? 0,
            'min' => $latest['min'] ?? null,
            'max' => $latest['max'] ?? null,
            'shop_count' => $latest['shop_count'] ?? 0,
            'updated_on' => $latest['updated_on'] ?? null,
            'source_label' => $latest['source_label'] ?? null,
            'currency' => $this->currency(),
            'featured_rank' => $item->is_featured ? 0 : 1,
            'category_position' => $category?->position ?? 999,
            'position' => (int) $item->position,
        ];
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function publicCard(array $card): array
    {
        unset($card['featured_rank'], $card['category_position'], $card['position']);

        return $card;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemPayload(MarketPriceItem $item): array
    {
        $category = $item->category;

        return [
            'id' => $item->id,
            'slug' => $item->slug,
            'name' => $item->name,
            'name_mm' => $item->name_myanmar,
            'unit' => $item->unit,
            'unit_mm' => $item->unit_myanmar,
            'description' => $item->description,
            'is_featured' => (bool) $item->is_featured,
            'image_url' => $item->image_url,
            'category' => $category === null ? null : [
                'key' => $category->slug,
                'label' => $category->name,
                'label_mm' => $category->name_myanmar,
                'icon' => $category->icon,
                'color' => $category->color,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function regionComparison(MarketPriceItem $item, string $selected): array
    {
        $regions = $this->regions();
        $keys = array_column($regions, 'key');
        $quotes = MarketPriceQuote::query()
            ->approved()
            ->where('item_id', $item->id)
            ->whereIn('region', $keys)
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->get()
            ->groupBy('region');

        return array_map(function (array $region) use ($quotes, $selected): array {
            $aggregate = $this->aggregateFromRows($quotes->get($region['key'], collect()));

            return [
                'key' => $region['key'],
                'name' => $region['name'],
                'myanmar' => $region['myanmar'],
                'selected' => $region['key'] === $selected,
                'price' => $aggregate['price'] ?? null,
                'change' => $aggregate['change'] ?? 0,
                'change_percent' => $aggregate['change_percent'] ?? 0,
                'updated_on' => $aggregate['updated_on'] ?? null,
                'shop_count' => $aggregate['shop_count'] ?? 0,
            ];
        }, $regions);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function historySeries(MarketPriceItem $item, string $region, int $days): array
    {
        $start = CarbonImmutable::today()->subDays($days - 1)->toDateString();

        $quotes = MarketPriceQuote::query()
            ->approved()
            ->where('item_id', $item->id)
            ->where('region', $region)
            ->where('recorded_on', '>=', $start)
            ->orderBy('recorded_on')
            ->get()
            ->groupBy(fn (MarketPriceQuote $quote) => $quote->recorded_on?->toDateString());

        $series = [];

        foreach ($quotes as $date => $rows) {
            if ($date === '') {
                continue;
            }

            $series[] = [
                'date' => (string) $date,
                'avg' => (int) round($rows->avg(fn (MarketPriceQuote $quote) => (int) $quote->price)),
                'min' => (int) $rows->min(fn (MarketPriceQuote $quote) => (int) $quote->price),
                'max' => (int) $rows->max(fn (MarketPriceQuote $quote) => (int) $quote->price),
                'count' => $rows->count(),
            ];
        }

        return $series;
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return array<string, mixed>|null
     */
    private function historyStats(array $history): ?array
    {
        if ($history === []) {
            return null;
        }

        $first = $history[0]['avg'];
        $last = $history[array_key_last($history)]['avg'];
        $avgValues = array_column($history, 'avg');
        $change = $last - $first;

        return [
            'low' => min(array_column($history, 'min')),
            'high' => max(array_column($history, 'max')),
            'average' => (int) round(array_sum($avgValues) / count($avgValues)),
            'change' => $change,
            'change_percent' => $first === 0 ? 0.0 : round(($change / $first) * 100, 1),
            'days' => count($history),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function nearbyForItem(MarketPriceItem $item, float $latitude, float $longitude, int $radiusKm): array
    {
        $radius = max(1, min((int) config('market_prices.max_nearby_radius_km', 50), $radiusKm));
        $since = CarbonImmutable::today()->subDays(30)->toDateString();

        $quotes = MarketPriceQuote::query()
            ->approved()
            ->where('item_id', $item->id)
            ->whereNotNull('shop_name')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('recorded_on', '>=', $since)
            ->with('business:id,name,slug,category,logo_url')
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->get();

        $latest = [];

        foreach ($quotes as $quote) {
            $key = mb_strtolower((string) $quote->shop_name);
            $latest[$key] ??= $quote;
        }

        return collect($latest)
            ->map(function (MarketPriceQuote $quote) use ($latitude, $longitude): array {
                return [
                    'id' => $quote->id,
                    'shop_name' => $quote->shop_name,
                    'business' => $this->businessPayload($quote),
                    'price' => (int) $quote->price,
                    'currency' => $this->currency(),
                    'region' => $quote->region,
                    'latitude' => (float) $quote->latitude,
                    'longitude' => (float) $quote->longitude,
                    'distance_km' => round($this->distanceKm($latitude, $longitude, (float) $quote->latitude, (float) $quote->longitude), 2),
                    'recorded_on' => $quote->recorded_on?->toDateString(),
                    'source' => $quote->source,
                    'source_label' => $quote->sourceLabel(),
                ];
            })
            ->filter(fn (array $row) => $row['distance_km'] <= $radius)
            ->sortBy('distance_km')
            ->take(20)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function businessPayload(MarketPriceQuote $quote): ?array
    {
        $business = $quote->business;

        if ($business === null) {
            return null;
        }

        return [
            'id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'category' => $business->category,
            'logo_url' => $business->logo_url,
        ];
    }

    /**
     * Tell the members watching this item that its price moved.
     *
     * The reading is the catalogue's own windowed aggregate rather than a second
     * query, and the fan-out is one bulk insert plus one stamping of the matched
     * alerts: this runs inside the request that approves a quote, so the previous
     * per-alert loop cost a hydrated copy of the item's whole quote history and
     * four writes per subscriber. The bulk path is the platform's fan-out
     * convention — inbox row, realtime banner under the fan-out limit, webhook —
     * which is why a large alert list no longer sends mail per recipient.
     */
    private function notifyAlerts(MarketPriceItem $item, string $region): void
    {
        if (! (bool) config('market_prices.alerts_enabled', true)) {
            return;
        }

        $aggregate = $this->latestMap([(int) $item->id], $region)[$item->id] ?? null;

        if ($aggregate === null || $aggregate['previous_price'] === null || $aggregate['change_percent'] == 0.0) {
            return;
        }

        $direction = $aggregate['change'] > 0 ? MarketPriceAlert::DIRECTION_UP : MarketPriceAlert::DIRECTION_DOWN;
        $magnitude = abs((float) $aggregate['change_percent']);
        $latestQuoteId = (int) $aggregate['latest_quote_id'];

        // The three guards the loop used to apply per row are expressible as
        // columns, so only the alerts that can be notified are loaded.
        $alerts = MarketPriceAlert::query()
            ->active()
            ->where('item_id', $item->id)
            ->whereIn('region', [$region, MarketPriceAlert::REGION_ALL])
            ->where(fn (Builder $query) => $query
                ->whereNull('last_notified_quote_id')
                ->orWhere('last_notified_quote_id', '!=', $latestQuoteId))
            ->where(fn (Builder $query) => $query
                ->where('direction', MarketPriceAlert::DIRECTION_ANY)
                ->orWhere('direction', $direction))
            ->where('threshold_percent', '<=', $magnitude)
            ->get();

        if ($alerts->isEmpty()) {
            return;
        }

        $word = $direction === MarketPriceAlert::DIRECTION_UP ? 'up' : 'down';
        $title = sprintf('%s price %s %.1f%%', $item->name, $word, $magnitude);
        $body = sprintf(
            'Now %s %s per %s in %s.',
            number_format((int) $aggregate['price']),
            $this->currency(),
            $item->unit,
            $this->region($region)['name'],
        );

        $this->notifications->notifyMany(
            $alerts->pluck('user_id')->map(static fn ($id) => (int) $id)->all(),
            'price_alert',
            $title,
            $body,
            [
                'item_id' => $item->id,
                'slug' => $item->slug,
                'region' => $region,
                'price' => $aggregate['price'],
                'change_percent' => $aggregate['change_percent'],
                'direction' => $direction,
            ],
        );

        // One stamp for the batch: every row here was notified by this quote, and
        // the dedupe key inside the inbox already collapsed repeat members to one.
        MarketPriceAlert::query()
            ->whereIn('id', $alerts->pluck('id')->all())
            ->update([
                'last_notified_at' => now(),
                'last_notified_quote_id' => $latestQuoteId,
            ]);
    }

    private function clampDays(mixed $days): int
    {
        $max = (int) config('market_prices.max_history_days', 180);

        return max(7, min($max, (int) ($days ?? config('market_prices.history_days', 30))));
    }

    private function cleanShopName(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
