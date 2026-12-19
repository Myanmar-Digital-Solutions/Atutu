<?php

namespace App\Modules\MarketPrices\Services;

use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceNotifyPref;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Models\MarketPriceWatch;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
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
            'weights' => $this->weights(),
            'myanmar_now' => $this->myanmarTime(CarbonImmutable::now('UTC')),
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
            'currency' => $item->priceCurrency(),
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
                    'currency' => $item?->priceCurrency() ?? $this->currency(),
                    'region' => $quote->region,
                    'latitude' => (float) $quote->latitude,
                    'longitude' => (float) $quote->longitude,
                    'distance_km' => round($distance, 2),
                    'recorded_on' => $quote->recorded_on?->toDateString(),
                    'recorded_at' => $this->myanmarTime($quote->readingAt()),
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
     * A member's own reading of a price.
     *
     * A report carries one number because that is what someone at a shop counter knows:
     * what they paid. The buy/sell pair belongs to the dealer-side sources — the admin
     * desk and the harvested feed — where both rates are published together.
     *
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
            'recorded_at' => CarbonImmutable::now($this->timezone()),
        ]);

        if ($quote->status === MarketPriceQuote::STATUS_APPROVED) {
            $this->notifyAlerts($item, $region);
        }

        return $quote;
    }

    /**
     * Admin-entered or imported quote. Published immediately.
     *
     * A dealer entry is a pair: the rate the shop buys at and the rate it sells at,
     * taken at one instant. `recorded_at` is that instant, and it is what "change since
     * the previous update" compares against, so two feeds a morning give two readings
     * instead of the second overwriting the first.
     *
     * @param  array{item_id: int, region: string, price: int, sell_price?: int|null, shop_name?: string|null, latitude?: float|null, longitude?: float|null, note?: string|null, recorded_on?: string|null, recorded_at?: string|null, source?: string}  $data
     */
    public function recordQuote(array $data, ?User $admin = null): MarketPriceQuote
    {
        $moment = $this->readingMoment($data['recorded_at'] ?? null);

        // History is windowed by day, so a reading that arrives with only a clock still
        // has to land in the right column or it disappears from its own chart.
        $day = $data['recorded_on'] ?? $moment?->toDateString() ?? CarbonImmutable::today()->toDateString();

        $quote = MarketPriceQuote::query()->create([
            'item_id' => (int) $data['item_id'],
            'region' => $this->resolveRegion($data['region'] ?? null),
            'price' => (int) $data['price'],
            'sell_price' => $this->sidePrice($data['sell_price'] ?? null),
            'shop_name' => $this->cleanShopName($data['shop_name'] ?? null),
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'source' => $data['source'] ?? MarketPriceQuote::SOURCE_ADMIN,
            'status' => MarketPriceQuote::STATUS_APPROVED,
            'reviewed_by' => $admin?->id,
            'reviewed_at' => now(),
            'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            'recorded_on' => $day,
            'recorded_at' => $moment?->timezone($this->appTimezone()),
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
            'max_history_days' => (int) config('market_prices.max_history_days', 365),
            'require_approval' => (bool) config('market_prices.require_approval', true),
            'currency' => $this->currency(),
            'timezone' => $this->timezone(),
            'ranges' => $this->ranges(),
        ];
    }

    /**
     * The history windows the board offers as chips, with both language labels.
     *
     * Shipping them from the server rather than hard-coding four chips in the clients
     * keeps the widest chip and the `days` ceiling the same fact, so a member can never
     * tap a range the API would reject.
     *
     * @return list<array{days: int, label: string, myanmar: string}>
     */
    public function ranges(): array
    {
        $ceiling = (int) config('market_prices.max_history_days', 365);

        return collect((array) config('market_prices.ranges', []))
            ->filter(fn (array $range) => (int) ($range['days'] ?? 0) <= $ceiling)
            ->map(fn (array $range) => [
                'days' => (int) $range['days'],
                'label' => (string) $range['label'],
                'myanmar' => (string) ($range['myanmar'] ?? $range['label']),
            ])
            ->values()
            ->all();
    }

    /**
     * The gold weights, so a converter on any client does the same arithmetic.
     *
     * @return array<string, float>
     */
    public function weights(): array
    {
        return collect((array) config('market_prices.weights', []))
            ->mapWithKeys(fn ($value, string $key) => [$key => (float) $value])
            ->all();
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

        // The aggregate only reads the newest reading and the one before it, so rank
        // readings per item and fetch those two instead of the whole quote history.
        // A reading is the instant the source says it was taken, falling back to the
        // day for anything recorded before readings carried a clock.
        $quotes = MarketPriceQuote::query()
            ->fromSub(
                MarketPriceQuote::query()
                    ->select(['id', 'item_id', 'price', 'sell_price', 'recorded_on', 'recorded_at', 'source'])
                    ->selectRaw('coalesce(recorded_at, recorded_on) as reading_at')
                    ->selectRaw('dense_rank() over (partition by item_id order by coalesce(recorded_at, recorded_on) desc) as recorded_date_rank')
                    ->approved()
                    ->whereIn('item_id', $itemIds)
                    ->where('region', $region),
                'ranked_quotes',
            )
            ->where('recorded_date_rank', '<=', 2)
            ->orderBy('item_id')
            ->orderByDesc('recorded_date_rank')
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
     * The newest reading and the one before it, flattened into the numbers a card shows.
     *
     * "The previous update" is the previous *reading*, not yesterday: a feed that
     * re-quotes gold at ten and again at two gives a change against ten, which is the
     * only comparison a member checking twice in one morning can act on. Rows without
     * an instant fall back to their day, so the seeded history of one price a day keeps
     * meaning the same thing it did before readings carried a clock.
     *
     * Buy and sell average separately because they are two facts about one market. An
     * item that only ever reports a single number leaves `sell` null rather than
     * inventing a spread, and callers draw one price instead of two.
     *
     * @param  Collection<int, MarketPriceQuote>|iterable<MarketPriceQuote>  $rows
     * @return array<string, mixed>|null
     */
    private function aggregateFromRows(iterable $rows): ?array
    {
        $rows = collect($rows)
            ->filter(fn (MarketPriceQuote $quote) => $quote->readingAt() !== null)
            ->sortByDesc(fn (MarketPriceQuote $quote) => $quote->readingAt()->format('Y-m-d H:i:s'))
            ->values();

        if ($rows->isEmpty()) {
            return null;
        }

        $readings = $rows
            ->groupBy(fn (MarketPriceQuote $quote) => $quote->readingAt()->format('Y-m-d H:i:s'))
            ->keys();

        $latest = $rows->filter(
            fn (MarketPriceQuote $quote) => $quote->readingAt()->format('Y-m-d H:i:s') === $readings[0],
        );
        $previous = $readings->count() > 1
            ? $rows->filter(
                fn (MarketPriceQuote $quote) => $quote->readingAt()->format('Y-m-d H:i:s') === $readings[1],
            )
            : collect();

        $side = function (Collection $collection, string $column) {
            $values = $collection
                ->map(fn (MarketPriceQuote $quote) => $quote->{$column})
                ->filter(static fn ($value) => $value !== null)
                ->values();

            return $values->isEmpty() ? null : (int) round($values->avg());
        };

        $buy = $side($latest, 'price');
        $sell = $side($latest, 'sell_price');
        $previousBuy = $side($previous, 'price');
        $previousSell = $side($previous, 'sell_price');

        if ($buy === null) {
            return null;
        }

        $movement = function (int|float|null $now, int|float|null $was) {
            if ($now === null || $was === null || $was == 0) {
                return [0, 0.0];
            }

            $change = (int) $now - (int) $was;

            return [$change, round(($change / (int) $was) * 100, 1)];
        };

        [$change, $changePercent] = $movement($buy, $previousBuy);
        [$sellChange, $sellChangePercent] = $movement($sell, $previousSell);

        // The newest reading carries the stamp and the byline, not whichever row the
        // ranking happened to return first.
        $stamp = $latest->first()->readingAt();

        return [
            'price' => (int) $buy,
            'sell_price' => $sell === null ? null : (int) $sell,
            'previous_price' => $previousBuy,
            'previous_sell_price' => $previousSell,
            'change' => $change,
            'change_percent' => $changePercent,
            'sell_change' => $sellChange,
            'sell_change_percent' => $sellChangePercent,
            'min' => (int) $latest->min(fn (MarketPriceQuote $quote) => (int) $quote->price),
            'max' => (int) $latest->max(fn (MarketPriceQuote $quote) => max((int) $quote->price, (int) ($quote->sell_price ?? $quote->price))),
            'shop_count' => $latest->count(),
            'updated_on' => $stamp->toDateString(),
            'updated_at' => $this->myanmarTime($stamp),
            'source' => $latest->first()->source,
            'source_label' => $latest->first()->sourceLabel(),
            'latest_quote_id' => (int) $latest->max('id'),
        ];
    }

    /**
     * A reading as Myanmar time with its offset written out.
     *
     * The rates are set in Yangon, so the app shows Yangon's clock to a member in
     * Bangkok and says so with `+06:30` rather than letting the phone silently
     * reinterpret the instant as local time.
     */
    public function myanmarTime(?\DateTimeInterface $moment): ?string
    {
        if ($moment === null) {
            return null;
        }

        return CarbonImmutable::instance($moment)
            ->timezone($this->timezone())
            ->format('Y-m-d\TH:i:sP');
    }

    public function timezone(): string
    {
        $zone = (string) config('market_prices.timezone', 'Asia/Yangon');

        return in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'Asia/Yangon';
    }

    /**
     * Eloquent writes a datetime cast in whatever zone the instance carries, so a clock
     * still sitting on the market's zone would be stored as its wall time and land six
     * and a half hours away from the reading the source reported.
     */
    private function appTimezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /**
     * @param  array<string, mixed>|null  $latest  the aggregate from `latestMap`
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
            'sell_price' => $latest['sell_price'] ?? null,
            'previous_price' => $latest['previous_price'] ?? null,
            'previous_sell_price' => $latest['previous_sell_price'] ?? null,
            'change' => $latest['change'] ?? 0,
            'change_percent' => $latest['change_percent'] ?? 0,
            'sell_change' => $latest['sell_change'] ?? 0,
            'sell_change_percent' => $latest['sell_change_percent'] ?? 0,
            'two_sided' => (bool) $item->has_sell_price,
            'min' => $latest['min'] ?? null,
            'max' => $latest['max'] ?? null,
            'shop_count' => $latest['shop_count'] ?? 0,
            'updated_on' => $latest['updated_on'] ?? null,
            'updated_at' => $latest['updated_at'] ?? null,
            'source_label' => $latest['source_label'] ?? null,
            'currency' => $item->priceCurrency(),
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
            'currency' => $item->priceCurrency(),
            'two_sided' => (bool) $item->has_sell_price,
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
                'sell_price' => $aggregate['sell_price'] ?? null,
                'change' => $aggregate['change'] ?? 0,
                'change_percent' => $aggregate['change_percent'] ?? 0,
                'updated_on' => $aggregate['updated_on'] ?? null,
                'updated_at' => $aggregate['updated_at'] ?? null,
                'shop_count' => $aggregate['shop_count'] ?? 0,
            ];
        }, $regions);
    }

    /**
     * One point per day, with the buy and the sell side kept apart.
     *
     * A dealer's spread is the story on this chart — gold rising while the buy rate
     * holds tells a member something a single line cannot — so each point carries both
     * sides instead of one blended number. `avg` stays as the buy value because the
     * surfaces that only ever plotted one line read it.
     *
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

            $buy = $rows->pluck('price')->filter()->values();

            if ($buy->isEmpty()) {
                continue;
            }

            $sell = $rows->pluck('sell_price')->filter()->values();
            $average = (int) round($buy->avg());

            $series[] = [
                'date' => (string) $date,
                'avg' => $average,
                'buy' => $average,
                'sell' => $sell->isEmpty() ? null : (int) round($sell->avg()),
                'min' => (int) $buy->min(),
                'max' => (int) max($buy->max(), $sell->isEmpty() ? $buy->max() : $sell->max()),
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
                    'currency' => $item->priceCurrency(),
                    'region' => $quote->region,
                    'latitude' => (float) $quote->latitude,
                    'longitude' => (float) $quote->longitude,
                    'distance_km' => round($this->distanceKm($latitude, $longitude, (float) $quote->latitude, (float) $quote->longitude), 2),
                    'recorded_on' => $quote->recorded_on?->toDateString(),
                    'recorded_at' => $this->myanmarTime($quote->readingAt()),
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
     *
     * Two groups read the same movement. An *alert* carries a direction and a
     * threshold, so it is judged against the buy rate the member set it on. A *watch*
     * is a pin that merely asks to be told, so any side moving is enough. Both groups
     * then pass through the member's switches, which is the only place the difference
     * between "follow this price" and "shout about it" is enforced.
     */
    private function notifyAlerts(MarketPriceItem $item, string $region): void
    {
        if (! (bool) config('market_prices.alerts_enabled', true)) {
            return;
        }

        $aggregate = $this->latestMap([(int) $item->id], $region)[$item->id] ?? null;

        if ($aggregate === null || $aggregate['previous_price'] === null) {
            return;
        }

        $latestQuoteId = (int) $aggregate['latest_quote_id'];
        $categorySlug = $item->category?->slug;

        if ((float) $aggregate['change_percent'] != 0.0) {
            $direction = $aggregate['change'] > 0 ? MarketPriceAlert::DIRECTION_UP : MarketPriceAlert::DIRECTION_DOWN;
            $magnitude = abs((float) $aggregate['change_percent']);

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

            if ($alerts->isNotEmpty()) {
                $recipients = $this->notifiable(
                    $alerts->pluck('user_id')->map(static fn ($id) => (int) $id)->all(),
                    $categorySlug,
                );

                if ($recipients !== []) {
                    $this->announce($item, $region, $aggregate, $direction, $magnitude, $recipients);

                    // One stamp for the batch: every row here was notified by this
                    // quote, and the dedupe key inside the inbox already collapsed
                    // repeat members to one. Members whose switches muted the shout
                    // are deliberately left unstamp, so switching the category back
                    // on lets the next movement reach them.
                    $stamped = $alerts
                        ->filter(fn (MarketPriceAlert $alert) => in_array((int) $alert->user_id, $recipients, true))
                        ->pluck('id');

                    if ($stamped->isNotEmpty()) {
                        MarketPriceAlert::query()
                            ->whereIn('id', $stamped->all())
                            ->update([
                                'last_notified_at' => now(),
                                'last_notified_quote_id' => $latestQuoteId,
                            ]);
                    }
                }
            }
        }

        $this->notifyWatchers($item, $region, $aggregate, $categorySlug, $latestQuoteId);
    }

    /**
     * Tell the members who pinned this item and left its shout switched on.
     *
     * A pin has no threshold, so the movement is judged as "either side changed" and the
     * message reports whichever side moved further; a member who pinned diesel wants to
     * hear about the shop price whether the dealer's buy rate or the retail sell rate
     * moved. `last_notified_quote_id` on the watch row keeps a repeat reading of the same
     * quote from shouting twice.
     */
    private function notifyWatchers(
        MarketPriceItem $item,
        string $region,
        array $aggregate,
        ?string $categorySlug,
        int $latestQuoteId,
    ): void {
        $buy = abs((float) $aggregate['change_percent']);
        $sell = abs((float) $aggregate['sell_change_percent']);
        $magnitude = max($buy, $sell);

        if ($magnitude == 0.0) {
            return;
        }

        $watches = MarketPriceWatch::query()
            ->notifying()
            ->where('item_id', $item->id)
            ->where(fn (Builder $query) => $query
                ->whereNull('last_notified_quote_id')
                ->orWhere('last_notified_quote_id', '!=', $latestQuoteId))
            ->get();

        if ($watches->isEmpty()) {
            return;
        }

        $recipients = $this->notifiable(
            $watches->pluck('user_id')->map(static fn ($id) => (int) $id)->all(),
            $categorySlug,
        );

        if ($recipients === []) {
            return;
        }

        $sellMoved = $sell > $buy;
        $moved = $sellMoved ? (int) $aggregate['sell_change'] : (int) $aggregate['change'];

        $this->announce(
            $item,
            $region,
            $aggregate,
            $moved > 0 ? MarketPriceAlert::DIRECTION_UP : MarketPriceAlert::DIRECTION_DOWN,
            $magnitude,
            $recipients,
        );

        $stamped = $watches
            ->filter(fn (MarketPriceWatch $watch) => in_array((int) $watch->user_id, $recipients, true))
            ->pluck('id');

        if ($stamped->isNotEmpty()) {
            MarketPriceWatch::query()
                ->whereIn('id', $stamped->all())
                ->update([
                    'last_notified_quote_id' => $latestQuoteId,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $aggregate
     */
    private function announce(
        MarketPriceItem $item,
        string $region,
        array $aggregate,
        string $direction,
        float $magnitude,
        array $userIds,
    ): void {
        $currency = $item->priceCurrency();
        $buy = number_format((int) $aggregate['price']);

        $price = $aggregate['sell_price'] === null
            ? $buy.' '.$currency
            : $buy.' / '.number_format((int) $aggregate['sell_price']).' '.$currency;

        $this->notifications->notifyMany(
            $userIds,
            'price_alert',
            sprintf('%s price %s %.1f%%', $item->name, $direction === MarketPriceAlert::DIRECTION_UP ? 'up' : 'down', $magnitude),
            sprintf(
                'Now %s per %s in %s.',
                $price,
                $item->unit,
                $this->region($region)['name'],
            ),
            [
                'item_id' => $item->id,
                'slug' => $item->slug,
                'region' => $region,
                'price' => $aggregate['price'],
                'sell_price' => $aggregate['sell_price'],
                'change_percent' => $aggregate['change_percent'],
                'sell_change_percent' => $aggregate['sell_change_percent'],
                'updated_at' => $aggregate['updated_at'],
                'direction' => $direction,
                'currency' => $currency,
            ],
        );
    }

    /**
     * The member's pinned prices, already carrying their latest numbers.
     *
     * Order comes from the stored `position`, not from the catalogue's, because the
     * point of a watch list is that the member decided what to look at first. The cards
     * reuse the board's own aggregate so a pinned item and the same item in the list
     * cannot disagree about a price.
     *
     * @return array<string, mixed>
     */
    public function watchList(User $user, ?string $regionKey = null): array
    {
        $region = $this->resolveRegion($regionKey);
        $rows = MarketPriceWatch::query()
            ->where('user_id', $user->id)
            ->with('item.category')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $items = $rows->map(fn (MarketPriceWatch $watch) => $watch->item)->filter()->values();
        $latest = $this->latestMap($items->pluck('id')->map(static fn ($id) => (int) $id)->all(), $region);

        $data = $rows
            ->filter(fn (MarketPriceWatch $watch) => $watch->item !== null)
            ->map(function (MarketPriceWatch $watch) use ($latest): array {
                $card = $this->publicCard($this->card($watch->item, $latest[$watch->item_id] ?? null));
                $card['notify'] = (bool) $watch->notify;
                $card['position'] = (int) $watch->position;

                return $card;
            })
            ->values()
            ->all();

        return [
            'data' => $data,
            'meta' => [
                'total' => count($data),
                'region' => $this->region($region),
                'currency' => $this->currency(),
            ],
        ];
    }

    /**
     * Pin an item, or change how it is pinned.
     *
     * Re-pinning an item someone already follows updates the notify switch instead of
     * failing or duplicating the row, so the client can send the same call from a star
     * that was tapped twice.
     */
    public function watch(User $user, MarketPriceItem $item, bool $notify = true): MarketPriceWatch
    {
        $watch = MarketPriceWatch::query()->firstOrNew([
            'user_id' => $user->id,
            'item_id' => $item->id,
        ]);

        if (! $watch->exists) {
            $watch->position = ((int) MarketPriceWatch::query()
                ->where('user_id', $user->id)
                ->max('position')) + 1;
        }

        $watch->notify = $notify;
        $watch->save();

        return $watch->load('item.category');
    }

    public function unwatch(User $user, MarketPriceItem $item): int
    {
        return MarketPriceWatch::query()
            ->where('user_id', $user->id)
            ->where('item_id', $item->id)
            ->delete();
    }

    public function setWatchNotify(User $user, MarketPriceItem $item, bool $notify): ?MarketPriceWatch
    {
        $watch = MarketPriceWatch::query()
            ->where('user_id', $user->id)
            ->where('item_id', $item->id)
            ->first();

        if ($watch === null) {
            return null;
        }

        $watch->forceFill(['notify' => $notify])->save();

        return $watch;
    }

    /**
     * Put the pinned list into the order the member sent.
     *
     * Items left out of the payload keep their place at the end rather than being
     * dropped: a reorder call carries the visible order, and an item that raced into the
     * list from another device should not be silently unpinned.
     *
     * @param  list<int|string>  $itemIds
     */
    public function reorderWatch(User $user, array $itemIds): int
    {
        $pinned = MarketPriceWatch::query()
            ->where('user_id', $user->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'item_id', 'position'])
            ->keyBy(fn (MarketPriceWatch $watch) => (int) $watch->item_id);

        $wanted = collect($itemIds)
            ->map(static fn ($id) => (int) $id)
            ->filter(fn (int $id) => $pinned->has($id))
            ->unique();

        $order = $wanted->values();
        $rest = $pinned->keys()->reject(fn (int $id) => $wanted->contains($id))->values();
        $sequence = $order->concat($rest);
        $updated = 0;

        // Positions are handed out from one, so the dragged sequence is numbered the same
        // way; comparing a one-based column against a zero-based index made rows that did
        // move look unchanged.
        foreach ($sequence as $index => $id) {
            $watch = $pinned[$id];
            $position = $index + 1;

            if ((int) $watch->position === $position) {
                continue;
            }

            MarketPriceWatch::query()->whereKey($watch->id)->update(['position' => $position]);
            $updated++;
        }

        return $updated;
    }

    /**
     * Which price movements may reach this member at all.
     *
     * The response lists every category plus the global switch and reports the stored
     * choice, defaulting to on, so a client renders switches without knowing the
     * catalogue and an absent row reads the same as an enabled one.
     *
     * @return array<string, mixed>
     */
    public function notifyPrefs(User $user): array
    {
        $rows = MarketPriceNotifyPref::query()->where('user_id', $user->id)->get();
        $global = $rows->first(fn (MarketPriceNotifyPref $row) => $row->scope === MarketPriceNotifyPref::SCOPE_GLOBAL);

        return [
            'global' => $global === null ? true : (bool) $global->enabled,
            'categories' => $this->categories()
                ->map(fn (MarketPriceCategory $category) => [
                    'key' => $category->slug,
                    'label' => $category->name,
                    'label_myanmar' => $category->name_myanmar,
                    'enabled' => $rows
                        ->first(fn (MarketPriceNotifyPref $row) => $row->scope === MarketPriceNotifyPref::SCOPE_CATEGORY
                            && $row->key === $category->slug)
                        ?->enabled ?? true,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Record a mute as a switch, not as a deleted row.
     *
     * @param  MarketPriceNotifyPref::SCOPE_*  $scope
     */
    public function setNotifyPref(User $user, string $scope, string $key, bool $enabled): MarketPriceNotifyPref
    {
        if ($scope === MarketPriceNotifyPref::SCOPE_GLOBAL) {
            $key = MarketPriceNotifyPref::GLOBAL_KEY;
        }

        return MarketPriceNotifyPref::query()->updateOrCreate(
            ['user_id' => $user->id, 'scope' => $scope, 'key' => $key],
            ['enabled' => $enabled],
        );
    }

    /**
     * The members whose switches let a movement in this category through.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function notifiable(array $userIds, ?string $categorySlug): array
    {
        if ($userIds === []) {
            return [];
        }

        $rows = MarketPriceNotifyPref::query()
            ->where('enabled', false)
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'scope', 'key']);

        if ($rows->isEmpty()) {
            return $userIds;
        }

        $blocked = [];

        foreach ($rows as $row) {
            if ($row->scope === MarketPriceNotifyPref::SCOPE_GLOBAL) {
                $blocked[$row->user_id] = true;
            } elseif ($row->scope === MarketPriceNotifyPref::SCOPE_CATEGORY && $row->key === $categorySlug) {
                $blocked[$row->user_id] = true;
            }
        }

        return array_values(array_diff($userIds, array_keys($blocked)));
    }

    private function clampDays(mixed $days): int
    {
        $max = (int) config('market_prices.max_history_days', 365);

        return max(7, min($max, (int) ($days ?? config('market_prices.history_days', 30))));
    }

    private function cleanShopName(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    /**
     * The sell side as a whole-kyat integer, or null when the source has no spread.
     */
    private function sidePrice(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) round((float) $value);
    }

    /**
     * A source's own reading instant, read as Myanmar time unless it says otherwise.
     *
     * A feed that stamps `2026-12-19T09:30:00+05:30` means 09:30 there; a feed that says
     * only `2026-12-19 09:30` is a Yangon desk, and reading that clock as the server's
     * timezone would move gold by an hour and a half.
     */
    private function readingMoment(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->timezone($this->timezone());
        }

        $raw = trim((string) $value);

        if (preg_match('/[zZ]$|[+-]\d{2}:?\d{2}$/', $raw) === 1) {
            try {
                return CarbonImmutable::parse($raw)->timezone($this->timezone());
            } catch (\Throwable) {
                return null;
            }
        }

        foreach (['Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            try {
                return CarbonImmutable::createFromFormat($format, $raw, $this->timezone());
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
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
