<?php

namespace Tests\Feature;

use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketPricesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketPricesSeeder::class);
    }

    public function test_meta_lists_catalogue_regions_featured_and_policy(): void
    {
        $response = $this->getJson('/api/prices/meta');

        $response->assertOk()
            ->assertJsonPath('currency', 'MMK')
            ->assertJsonPath('region.key', 'yangon')
            ->assertJsonPath('signed_in', false)
            ->assertJsonStructure([
                'regions' => [['key', 'name', 'myanmar', 'latitude', 'longitude']],
                'categories' => [['key', 'label', 'label_myanmar', 'icon', 'color', 'count']],
                'featured' => [['slug', 'name', 'price', 'change_percent', 'category']],
                'movers' => [['slug', 'name', 'price']],
                'stats' => ['items', 'categories', 'quotes', 'pending', 'reports_today', 'alerts', 'updated_at'],
                'policy' => ['report_min', 'report_max', 'history_days', 'require_approval', 'currency'],
            ]);

        $this->assertCount(6, $response->json('regions'));
        $this->assertGreaterThanOrEqual(8, $response->json('stats.items'));
        $this->assertSame('fruits', collect($response->json('categories'))->firstWhere('key', 'fruits')['key']);
    }

    public function test_meta_marks_signed_in_users(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/prices/meta')
            ->assertOk()
            ->assertJsonPath('signed_in', true);
    }

    public function test_items_can_be_searched_filtered_and_sorted(): void
    {
        $search = $this->getJson('/api/prices/items?q=banana');

        $search->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', 'banana')
            ->assertJsonPath('data.0.category.key', 'fruits');

        $this->assertGreaterThan(0, $search->json('data.0.price'));

        $gold = $this->getJson('/api/prices/items?category=gold&limit=50');

        $gold->assertOk();
        $this->assertSame(count($gold->json('data')), $gold->json('meta.total'));

        // The grades a Yangon jeweller quotes, as a pair, and the world spot in the
        // currency it is actually published in.
        $slugs = array_column($gold->json('data'), 'slug');
        $this->assertContains('gold-16-pe', $slugs);
        $this->assertContains('gold-15-pe', $slugs);
        $this->assertContains('gold-thai', $slugs);

        $pair = collect($gold->json('data'))->firstWhere('slug', 'gold-16-pe');
        $this->assertGreaterThan(0, $pair['price']);
        $this->assertGreaterThanOrEqual($pair['price'], $pair['sell_price']);
        $this->assertTrue($pair['two_sided']);
        $this->assertSame('MMK', $pair['currency']);
        $this->assertArrayHasKey('sell_change_percent', $pair);
        $this->assertArrayHasKey('updated_at', $pair);

        $spot = collect($gold->json('data'))->firstWhere('slug', 'gold-spot-usd');
        $this->assertSame('USD', $spot['currency']);
        $this->assertNull($spot['sell_price']);

        $this->assertSame('MMK', $gold->json('meta.currency'));

        $sorted = $this->getJson('/api/prices/items?sort=price_low&limit=50')->assertOk()->json('data');
        $prices = array_values(array_filter(array_column($sorted, 'price'), fn ($price) => $price !== null));
        $this->assertSame($prices, collect($prices)->sort()->values()->all());

        $paginated = $this->getJson('/api/prices/items?limit=5&page=2')->assertOk();
        $this->assertSame(2, $paginated->json('meta.page'));
        $this->assertTrue($paginated->json('meta.has_more'));
    }

    public function test_default_and_name_orders_page_without_gaps_or_repeats(): void
    {
        foreach (['featured', 'name'] as $sort) {
            $first = $this->getJson('/api/prices/items?sort='.$sort.'&limit=5&page=1')->assertOk();
            $second = $this->getJson('/api/prices/items?sort='.$sort.'&limit=5&page=2')->assertOk();

            $firstIds = array_column($first->json('data'), 'id');
            $secondIds = array_column($second->json('data'), 'id');

            $this->assertCount(5, $firstIds);
            $this->assertCount(5, $secondIds);
            $this->assertSame([], array_intersect($firstIds, $secondIds), $sort.' pages overlap');
            $this->assertSame($first->json('meta.total'), $second->json('meta.total'));

            if ($sort === 'name') {
                $names = array_column($first->json('data'), 'name');
                $expected = $names;
                usort($expected, 'strnatcasecmp');

                $this->assertSame($expected, $names);
            }
        }
    }

    public function test_items_reject_unknown_region_and_sort(): void
    {
        $this->getJson('/api/prices/items?region=atlantis')
            ->assertStatus(422)
            ->assertJsonValidationErrors('region');

        $this->getJson('/api/prices/items?sort=alphabetical')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_meta_includes_commerce_categories_and_items(): void
    {
        $categories = collect($this->getJson('/api/prices/meta')->json('categories'))->keyBy('key');

        foreach (['restaurants', 'digital', 'transport'] as $key) {
            $this->assertTrue($categories->has($key), "Missing {$key} category.");
            $this->assertGreaterThan(0, $categories[$key]['count']);
        }

        foreach (['mohinga' => 'restaurants', 'ebook' => 'digital', 'ybs-fare' => 'transport'] as $slug => $category) {
            $this->getJson('/api/prices/items?q='.$slug)
                ->assertOk()
                ->assertJsonPath('data.0.slug', $slug)
                ->assertJsonPath('data.0.category.key', $category);
        }
    }

    public function test_item_detail_exposes_related_commerce_content(): void
    {
        $response = $this->getJson('/api/prices/items/mohinga?region=yangon');

        $response->assertOk()
            ->assertJsonStructure([
                'related' => ['businesses', 'products', 'dishes', 'promotions', 'coupons', 'membership', 'bus_routes'],
            ]);

        $this->assertSame([], $response->json('related.bus_routes'));

        BusRoute::query()->create([
            'line_number' => 'YBS 1',
            'origin' => 'Bogyoke',
            'destination' => 'Hledan',
            'fare' => 300,
            'is_active' => true,
            'position' => 1,
        ]);

        $transport = $this->getJson('/api/prices/items/ybs-fare?region=yangon')->assertOk();

        $this->assertSame('YBS 1', $transport->json('related.bus_routes.0.line_number'));
    }

    public function test_nearby_quotes_can_link_to_a_business(): void
    {
        $business = Business::query()->create([
            'name' => 'Bogyoke Market',
            'slug' => 'bogyoke-market',
            'category' => Business::CATEGORY_RETAIL,
            'latitude' => 16.7806,
            'longitude' => 96.1553,
            'is_active' => true,
        ]);

        MarketPriceQuote::query()
            ->where('shop_name', 'Bogyoke Market')
            ->update(['business_id' => $business->id]);

        $rows = $this->getJson('/api/prices/nearby?latitude=16.8409&longitude=96.1735&radius_km=10&item=banana')
            ->assertOk()
            ->json('data');

        $linked = collect($rows)->firstWhere('business.slug', 'bogyoke-market');

        $this->assertNotNull($linked);
        $this->assertSame($business->id, $linked['business']['id']);
    }

    public function test_item_detail_returns_history_regions_and_stats(): void
    {
        $response = $this->getJson('/api/prices/items/banana?region=yangon&days=30');

        $response->assertOk()
            ->assertJsonPath('item.slug', 'banana')
            ->assertJsonPath('item.name_mm', 'ငှက်ပျောသီး')
            ->assertJsonPath('region.key', 'yangon')
            ->assertJsonStructure([
                'latest' => ['price', 'previous_price', 'change', 'change_percent', 'shop_count', 'updated_on', 'source_label'],
                'history' => [['date', 'avg', 'min', 'max', 'count']],
                'stats' => ['low', 'high', 'average', 'change', 'change_percent', 'days'],
                'regions' => [['key', 'name', 'selected', 'price']],
                'policy',
            ]);

        $this->assertCount(6, $response->json('regions'));
        $this->assertGreaterThan(0, $response->json('latest.price'));
        $this->assertGreaterThan(0, count($response->json('history')));
        $this->assertGreaterThanOrEqual($response->json('stats.average'), $response->json('stats.high'));
        $this->assertLessThanOrEqual($response->json('stats.average'), $response->json('stats.low'));
    }

    public function test_item_detail_includes_the_callers_alert(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/prices/alerts', [
            'item' => 'banana',
            'region' => 'yangon',
            'direction' => 'up',
            'threshold_percent' => 5,
        ])->assertCreated();

        $this->getJson('/api/prices/items/banana?region=yangon')
            ->assertOk()
            ->assertJsonPath('alert.region', 'yangon')
            ->assertJsonPath('alert.direction', 'up');
    }

    public function test_unknown_or_inactive_item_is_not_found(): void
    {
        $this->getJson('/api/prices/items/unicorn')->assertNotFound();

        MarketPriceItem::query()->where('slug', 'banana')->update(['is_active' => false]);

        $this->getJson('/api/prices/items/banana')->assertNotFound();
    }

    public function test_history_endpoint_clamps_days_and_returns_stats(): void
    {
        $response = $this->getJson('/api/prices/items/banana/history?region=mandalay&days=7');

        $response->assertOk()
            ->assertJsonPath('region.key', 'mandalay')
            ->assertJsonPath('days', 7)
            ->assertJsonStructure(['history', 'stats' => ['low', 'high', 'average'], 'currency']);

        $this->assertLessThanOrEqual(7, count($response->json('history')));

        $this->getJson('/api/prices/items/banana/history?days=999')
            ->assertStatus(422)
            ->assertJsonValidationErrors('days');
    }

    public function test_nearby_returns_shops_within_radius_sorted_by_distance(): void
    {
        $response = $this->getJson('/api/prices/nearby?latitude=16.8409&longitude=96.1735&radius_km=10');

        $response->assertOk()
            ->assertJsonPath('filters.radius_km', 10)
            ->assertJsonStructure([
                'data' => [['id', 'shop_name', 'price', 'distance_km', 'region', 'item']],
                'meta' => ['returned', 'currency'],
            ]);

        $rows = $response->json('data');

        $this->assertNotEmpty($rows);
        $distances = array_column($rows, 'distance_km');
        $this->assertSame($distances, collect($distances)->sort()->values()->all());
        $this->assertLessThanOrEqual(10.0, max($distances));

        $bananaOnly = $this->getJson('/api/prices/nearby?latitude=16.8409&longitude=96.1735&radius_km=10&item=banana')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($bananaOnly);
        $this->assertSame(['banana'], array_values(array_unique(array_column(array_column($bananaOnly, 'item'), 'slug'))));
    }

    public function test_nearby_validates_coordinates_and_item(): void
    {
        $this->getJson('/api/prices/nearby')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        $this->getJson('/api/prices/nearby?latitude=16.84&longitude=96.17&item=unicorn')
            ->assertNotFound();
    }

    public function test_alerts_require_auth_and_are_scoped_to_the_owner(): void
    {
        $this->getJson('/api/prices/alerts')->assertUnauthorized();
        $this->postJson('/api/prices/alerts', ['item' => 'banana'])->assertUnauthorized();

        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($owner);

        $created = $this->postJson('/api/prices/alerts', [
            'item' => 'banana',
            'region' => 'yangon',
            'direction' => 'up',
            'threshold_percent' => 5,
        ]);

        $created->assertCreated()
            ->assertJsonPath('alert.item.slug', 'banana')
            ->assertJsonPath('alert.region', 'yangon')
            ->assertJsonPath('alert.direction', 'up')
            ->assertJsonPath('alert.threshold_percent', 5)
            ->assertJsonPath('message', 'Price alert saved.');

        $second = $this->postJson('/api/prices/alerts', [
            'item' => 'banana',
            'region' => 'yangon',
            'direction' => 'down',
            'threshold_percent' => 8,
        ])->assertCreated();

        $this->assertSame($created->json('alert.id'), $second->json('alert.id'));
        $this->assertSame(1, MarketPriceAlert::query()->where('user_id', $owner->id)->count());

        $this->getJson('/api/prices/alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.direction', 'down')
            ->assertJsonPath('alerts_enabled', true);

        Sanctum::actingAs($other);

        $this->getJson('/api/prices/alerts')->assertOk()->assertJsonPath('count', 0);

        $alertId = $created->json('alert.id');
        $this->deleteJson('/api/prices/alerts/'.$alertId)->assertNotFound();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/prices/alerts/'.$alertId)
            ->assertOk()
            ->assertJsonPath('message', 'Price alert removed.');

        $this->assertDatabaseMissing('market_price_alerts', ['id' => $alertId]);
    }

    public function test_alert_validation_rejects_unknown_item_region_and_threshold(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/prices/alerts', ['item' => 'unicorn'])->assertNotFound();

        $this->postJson('/api/prices/alerts', ['item' => 'banana', 'region' => 'atlantis'])
            ->assertStatus(422);

        $this->postJson('/api/prices/alerts', ['item' => 'banana', 'threshold_percent' => 101])
            ->assertStatus(422)
            ->assertJsonValidationErrors('threshold_percent');

        $this->postJson('/api/prices/alerts', ['item' => 'banana', 'direction' => 'sideways'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_reports_are_pending_until_approved(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3450,
            'region' => 'yangon',
            'shop_name' => 'Test Corner Shop',
            'note' => 'Loose bunch, morning price.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('report.status', MarketPriceQuote::STATUS_PENDING)
            ->assertJsonPath('report.source', MarketPriceQuote::SOURCE_USER)
            ->assertJsonPath('report.shop_name', 'Test Corner Shop')
            ->assertJsonPath('message', 'Thanks — your price was sent for review.');

        $this->assertDatabaseHas('market_price_quotes', [
            'item_id' => MarketPriceItem::query()->where('slug', 'banana')->value('id'),
            'price' => 3450,
            'region' => 'yangon',
            'source' => MarketPriceQuote::SOURCE_USER,
            'status' => MarketPriceQuote::STATUS_PENDING,
            'submitted_by' => $user->id,
        ]);

        $this->getJson('/api/prices/meta')
            ->assertOk()
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('stats.reports_today', 1);

        $submissions = $this->getJson('/api/prices/submissions')->assertOk();
        $this->assertSame(1, $submissions->json('meta.total'));
        $this->assertSame(3450, $submissions->json('data.0.price'));
        $this->assertSame(MarketPriceQuote::STATUS_PENDING, $submissions->json('data.0.status'));
    }

    public function test_reports_skip_review_when_approval_is_disabled(): void
    {
        config(['market_prices.require_approval' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3500,
            'region' => 'yangon',
        ])
            ->assertCreated()
            ->assertJsonPath('report.status', MarketPriceQuote::STATUS_APPROVED)
            ->assertJsonPath('message', 'Thanks — your price is live.');
    }

    public function test_reports_validate_price_region_and_shop(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/prices/items/banana/reports', [
            'price' => 10,
            'region' => 'yangon',
        ])->assertStatus(422)->assertJsonValidationErrors('price');

        $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3000,
            'region' => 'atlantis',
        ])->assertStatus(422)->assertJsonValidationErrors('region');

        $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3000,
            'region' => 'yangon',
            'shop_name' => str_repeat('a', 121),
        ])->assertStatus(422)->assertJsonValidationErrors('shop_name');

        $this->postJson('/api/prices/items/unicorn/reports', [
            'price' => 3000,
            'region' => 'yangon',
        ])->assertNotFound();
    }

    public function test_admin_can_approve_pending_reports(): void
    {
        $reporter = User::factory()->create();
        Sanctum::actingAs($reporter);

        $reportId = $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3600,
            'region' => 'yangon',
            'shop_name' => 'Approved Shop',
        ])->assertCreated()->json('report.id');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->post(route('admin.prices.quotes.approve', $reportId))
            ->assertRedirect();

        $quote = MarketPriceQuote::query()->findOrFail($reportId);
        $this->assertSame(MarketPriceQuote::STATUS_APPROVED, $quote->status);
        $this->assertSame($admin->id, $quote->reviewed_by);
        $this->assertNotNull($quote->reviewed_at);
    }

    /**
     * The alert fan-out is the one place a single quote write can cost hundreds of
     * queries, so it is pinned here from both sides: everyone who matches is reached
     * exactly once, and the two who must not be notified stay un-stamped.
     */
    public function test_a_published_quote_notifies_every_matching_alert_once(): void
    {
        $service = app(MarketPriceService::class);

        $item = MarketPriceItem::query()->create([
            'category_id' => MarketPriceCategory::query()->value('id'),
            'slug' => 'lychee-probe',
            'name' => 'Lychee',
            'unit' => 'basket',
        ]);

        $admin = User::factory()->admin()->create();
        $watchers = User::factory()->count(4)->create();

        foreach ($watchers as $user) {
            MarketPriceAlert::query()->create([
                'user_id' => $user->id,
                'item_id' => $item->id,
                'region' => 'yangon',
                'direction' => MarketPriceAlert::DIRECTION_UP,
                'threshold_percent' => 10,
            ]);
        }

        $wrongDirection = User::factory()->create();
        MarketPriceAlert::query()->create([
            'user_id' => $wrongDirection->id,
            'item_id' => $item->id,
            'region' => 'yangon',
            'direction' => MarketPriceAlert::DIRECTION_DOWN,
            'threshold_percent' => 5,
        ]);

        $aboveThreshold = User::factory()->create();
        MarketPriceAlert::query()->create([
            'user_id' => $aboveThreshold->id,
            'item_id' => $item->id,
            'region' => 'yangon',
            'direction' => MarketPriceAlert::DIRECTION_ANY,
            'threshold_percent' => 25,
        ]);

        $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => 1000,
            'recorded_on' => now()->subDay()->toDateString(),
        ], $admin);

        // One dated price has no previous day to move against, so nothing is due.
        $this->assertSame(0, UserNotification::query()->where('type', 'price_alert')->count());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $second = $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => 1200,
            'recorded_on' => now()->toDateString(),
        ], $admin);

        // The fan-out is one statement for the whole list, not one per subscriber:
        // this endpoint runs inside the request that approves the quote. SQLite gets
        // "insert or ignore into", so only the table and verb are matched.
        $inboxWrites = array_filter(
            DB::getQueryLog(),
            fn (array $log): bool => str_contains(mb_strtolower($log['query']), 'insert')
                && str_contains(mb_strtolower($log['query']), 'user_notifications'),
        );

        DB::disableQueryLog();
        DB::flushQueryLog();

        $this->assertCount(1, $inboxWrites);
        $notified = UserNotification::query()->where('type', 'price_alert')->get();

        $this->assertCount(4, $notified);
        $this->assertSame(
            $watchers->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            $notified->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        );
        $this->assertSame('Lychee price up 20.0%', $notified->first()->title);
        $this->assertStringContainsString('1,200 MMK per basket', (string) $notified->first()->body);
        $this->assertSame('lychee-probe', $notified->first()->data['slug']);
        $this->assertSame(20.0, (float) $notified->first()->data['change_percent']);
        $this->assertSame(MarketPriceAlert::DIRECTION_UP, $notified->first()->data['direction']);

        $this->assertSame((int) $second->id, (int) MarketPriceAlert::query()
            ->where('user_id', $watchers->first()->id)
            ->value('last_notified_quote_id'));
        $this->assertNotNull(MarketPriceAlert::query()->where('user_id', $watchers->first()->id)->value('last_notified_at'));

        foreach ([$wrongDirection, $aboveThreshold] as $untouched) {
            $this->assertNull(MarketPriceAlert::query()->where('user_id', $untouched->id)->value('last_notified_at'));
        }

        // A second quote that leaves the day's average where it was must not repeat
        // the news, but the stamp still moves to the newest quote.
        $third = $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => 1200,
            'recorded_on' => now()->toDateString(),
        ], $admin);

        $this->assertSame(4, UserNotification::query()->where('type', 'price_alert')->count());
        $this->assertSame((int) $third->id, (int) MarketPriceAlert::query()
            ->where('user_id', $watchers->first()->id)
            ->value('last_notified_quote_id'));
    }

    public function test_admin_can_reject_pending_reports_with_a_reason(): void
    {
        $reporter = User::factory()->create();
        Sanctum::actingAs($reporter);

        $reportId = $this->postJson('/api/prices/items/banana/reports', [
            'price' => 3600,
            'region' => 'yangon',
        ])->assertCreated()->json('report.id');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->post(route('admin.prices.quotes.reject', $reportId), ['reason' => 'Looks like a typo.'])
            ->assertRedirect();

        $quote = MarketPriceQuote::query()->findOrFail($reportId);
        $this->assertSame(MarketPriceQuote::STATUS_REJECTED, $quote->status);
        $this->assertSame('Looks like a typo.', $quote->rejection_reason);

        Sanctum::actingAs($reporter);
        $this->getJson('/api/prices/submissions')
            ->assertOk()
            ->assertJsonPath('data.0.status', MarketPriceQuote::STATUS_REJECTED)
            ->assertJsonPath('data.0.rejection_reason', 'Looks like a typo.');
    }

    public function test_disabled_module_returns_not_found(): void
    {
        config(['market_prices.enabled' => false]);

        $this->getJson('/api/prices/meta')->assertNotFound();
        $this->getJson('/api/prices/items')->assertNotFound();
        $this->getJson('/api/prices/items/banana')->assertNotFound();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/prices/alerts')->assertNotFound();
    }

    public function test_admins_can_upload_replace_and_remove_a_price_item_image(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $item = MarketPriceItem::query()->where('slug', 'banana')->sole();
        $directory = 'market-prices/items/'.$item->id;

        $payload = [
            'category_id' => $item->category_id,
            'name' => $item->name,
            'name_myanmar' => $item->name_myanmar,
            'unit' => $item->unit,
            'is_active' => 1,
        ];

        $this->actingAs($admin)
            ->patch(route('admin.prices.items.update', $item), $payload + [
                'image' => UploadedFile::fake()->image('banana.png'),
            ])
            ->assertRedirect(route('admin.prices.items'));

        $item->refresh();

        $this->assertStringContainsString($directory, (string) $item->image_url);
        $this->assertCount(1, Storage::disk('public')->allFiles($directory));

        $this->actingAs($admin)
            ->patch(route('admin.prices.items.update', $item), $payload + [
                'position' => 2,
                'image' => UploadedFile::fake()->image('banana-basket.jpg'),
            ])
            ->assertRedirect(route('admin.prices.items'));

        $this->assertCount(1, Storage::disk('public')->allFiles($directory));

        $this->actingAs($admin)
            ->patch(route('admin.prices.items.update', $item), $payload + [
                'position' => 3,
                'remove_image' => 1,
            ])
            ->assertRedirect(route('admin.prices.items'));

        $this->assertNull($item->refresh()->image_url);
        $this->assertSame([], Storage::disk('public')->allFiles($directory));
    }

    public function test_price_item_images_are_rejected_unless_they_are_photos(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $item = MarketPriceItem::query()->where('slug', 'banana')->sole();

        $this->actingAs($admin)
            ->patch(route('admin.prices.items.update', $item), [
                'category_id' => $item->category_id,
                'name' => $item->name,
                'name_myanmar' => $item->name_myanmar,
                'unit' => $item->unit,
                'is_active' => 1,
                'image' => UploadedFile::fake()->create('banana.pdf', 40, 'application/pdf'),
            ])
            ->assertSessionHasErrors('image');

        $this->assertNull($item->refresh()->image_url);
        $this->assertSame([], Storage::disk('public')->allFiles('market-prices'));
    }

    public function test_item_images_reach_the_catalogue_payloads(): void
    {
        MarketPriceItem::query()
            ->where('slug', 'banana')
            ->update(['image_url' => 'https://cdn.atutu.test/prices/banana.png']);

        $this->getJson('/api/prices/items/banana')
            ->assertOk()
            ->assertJsonPath('item.image_url', 'https://cdn.atutu.test/prices/banana.png');

        $cards = $this->getJson('/api/prices/items?q=banana')
            ->assertOk()
            ->json('data');

        $this->assertSame(
            'https://cdn.atutu.test/prices/banana.png',
            collect($cards)->firstWhere('slug', 'banana')['image_url'] ?? null,
        );
    }

    public function test_a_second_reading_the_same_day_moves_the_price_against_the_first(): void
    {
        $item = MarketPriceItem::query()->where('slug', 'gold-16-pe')->firstOrFail();
        $service = app(MarketPriceService::class);
        $today = CarbonImmutable::today()->toDateString();
        $this->clearReadings($item);

        $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => 8000000,
            'sell_price' => 8200000,
            'recorded_at' => $today.' 09:30',
        ]);

        $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => 8400000,
            'sell_price' => 8500000,
            'recorded_at' => $today.' 15:30',
        ]);

        $card = collect($this->getJson('/api/prices/items?q=Myanmar%20gold%2016')
            ->assertOk()
            ->json('data'))
            ->firstWhere('slug', 'gold-16-pe');

        // Both readings are the same calendar day, so a change against yesterday would
        // be flat; the board compares readings instead, and says when it was taken.
        $this->assertSame(8400000, $card['price']);
        $this->assertSame(8000000, $card['previous_price']);
        $this->assertSame(400000, $card['change']);
        $this->assertSame(5.0, (float) $card['change_percent']);
        $this->assertSame(8500000, $card['sell_price']);
        $this->assertSame(300000, $card['sell_change']);
        $this->assertSame($today, $card['updated_on']);
        $this->assertSame($today.'T15:30:00+06:30', $card['updated_at']);
    }

    public function test_history_plots_buy_and_sell_together(): void
    {
        $item = MarketPriceItem::query()->where('slug', 'usd')->firstOrFail();
        $service = app(MarketPriceService::class);
        $today = CarbonImmutable::today();
        $this->clearReadings($item);

        foreach ([[-2, 4300, 4450], [-1, 4350, 4500], [0, 4400, 4560]] as [$offset, $buy, $sell]) {
            $service->recordQuote([
                'item_id' => $item->id,
                'region' => 'yangon',
                'price' => $buy,
                'sell_price' => $sell,
                'recorded_on' => $today->copy()->subDays(abs($offset))->toDateString(),
            ]);
        }

        $history = $this->getJson('/api/prices/items/usd/history?days=7')
            ->assertOk()
            ->json('history');

        $last = collect($history)->firstWhere('date', $today->toDateString());

        $this->assertSame(4400, $last['buy']);
        $this->assertSame(4560, $last['sell']);
        $this->assertSame(4400, $last['avg'], 'the single-line readers still get the buy side');
        $this->assertSame(4400, $last['min']);
        $this->assertSame(4560, $last['max']);
    }

    public function test_every_history_range_and_the_gold_weights_come_from_the_server(): void
    {
        $meta = $this->getJson('/api/prices/meta')->assertOk()->json();

        $this->assertSame([7, 30, 180, 365], array_column($meta['policy']['ranges'], 'days'));
        $this->assertSame('Asia/Yangon', $meta['policy']['timezone']);
        $this->assertSame(16.3293, $meta['weights']['gram_per_kyattha']);
        $this->assertStringEndsWith('+06:30', $meta['myanmar_now']);
        $this->assertSame(365, $meta['policy']['max_history_days']);

        // A range the ceiling allows must be allowed by the route that serves it too.
        $this->getJson('/api/prices/items/banana/history?days=365')->assertOk();
        $this->getJson('/api/prices/items/banana/history?days=366')->assertStatus(422);
    }

    public function test_a_member_pins_prices_and_the_pin_survives_their_own_order(): void
    {
        Sanctum::actingAs($user = User::factory()->create());

        $this->postJson('/api/prices/watch', ['item' => 'diesel', 'notify' => true])
            ->assertCreated()
            ->assertJsonPath('watch.slug', 'diesel');
        $this->postJson('/api/prices/watch', ['item' => 'gold-16-pe'])->assertCreated();
        $this->postJson('/api/prices/watch', ['item' => 'usd'])->assertCreated();

        $pinned = $this->getJson('/api/prices/watch')->assertOk();
        $this->assertSame(['diesel', 'gold-16-pe', 'usd'], array_column($pinned->json('data'), 'slug'));
        $this->assertGreaterThan(0, $pinned->json('data.0.price'), 'a pin is shown with its live price');

        // Re-pinning an item updates the shout switch rather than duplicating the row.
        $this->postJson('/api/prices/watch', ['item' => 'diesel', 'notify' => false])->assertCreated();
        $this->assertSame(3, $this->getJson('/api/prices/watch')->assertOk()->json('meta.total'));
        $this->assertFalse(collect($this->getJson('/api/prices/watch')->json('data'))
            ->firstWhere('slug', 'diesel')['notify']);

        $this->putJson('/api/prices/watch/order', ['items' => ['usd', 'diesel', 'gold-16-pe']])
            ->assertOk()
            ->assertJsonPath('ordered', 3);

        $this->assertSame(
            ['usd', 'diesel', 'gold-16-pe'],
            array_column($this->getJson('/api/prices/watch')->assertOk()->json('data'), 'slug'),
        );

        $this->putJson('/api/prices/watch/notify', ['item' => 'diesel', 'notify' => true])
            ->assertOk()
            ->assertJsonPath('watch.notify', true);

        $this->deleteJson('/api/prices/watch/gold-16-pe')->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(2, $this->getJson('/api/prices/watch')->assertOk()->json('meta.total'));
        $this->assertDatabaseMissing('market_price_watch', ['user_id' => $user->id, 'item_id' => MarketPriceItem::query()->where('slug', 'gold-16-pe')->value('id')]);
    }

    public function test_the_watch_list_is_each_members_own(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/prices/watch', ['item' => 'diesel'])->assertCreated();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/prices/watch')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson('/api/prices/watch/diesel')->assertOk()->assertJsonPath('removed', 0);
    }

    public function test_a_category_mute_quiets_that_category_without_unpinning_it(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $service = app(MarketPriceService::class);
        $fuel = MarketPriceItem::query()->where('slug', 'diesel')->firstOrFail();
        $food = MarketPriceItem::query()->where('slug', 'banana')->firstOrFail();

        $service->watch($user, $fuel);
        $service->watch($user, $food);

        $prefs = $this->putJson('/api/prices/notify-prefs', ['categories' => [['key' => 'fuel', 'enabled' => false]]])
            ->assertOk()
            ->json('notify');

        $this->assertTrue($prefs['global']);
        $this->assertFalse(collect($prefs['categories'])->firstWhere('key', 'fuel')['enabled']);
        $this->assertTrue(collect($prefs['categories'])->firstWhere('key', 'fruits')['enabled']);

        $this->movePrice($service, $fuel, 2800, 3000);
        $this->assertSame(0, UserNotification::query()->where('type', 'price_alert')->count());

        $this->movePrice($service, $food, 3500, 4000);
        $this->assertSame(1, UserNotification::query()->where('type', 'price_alert')->count());

        // The pin is still there — a mute is a switch, not an unpin.
        $this->assertSame(2, $this->getJson('/api/prices/watch')->assertOk()->json('meta.total'));

        $this->putJson('/api/prices/notify-prefs', ['global' => false])->assertOk();
        $this->movePrice($service, $food, 4000, 4600);
        $this->assertSame(1, UserNotification::query()->where('type', 'price_alert')->count());
    }

    public function test_a_pin_without_the_shout_switch_stays_quiet(): void
    {
        Sanctum::actingAs($user = User::factory()->create());
        $service = app(MarketPriceService::class);
        $item = MarketPriceItem::query()->where('slug', 'diesel')->firstOrFail();

        $service->watch($user, $item, false);
        $this->movePrice($service, $item, 2800, 3100);

        $this->assertSame(0, UserNotification::query()->where('type', 'price_alert')->count());

        $service->watch($user, $item, true);
        $this->movePrice($service, $item, 3100, 3400);

        $this->assertSame(1, UserNotification::query()->where('type', 'price_alert')->count());
    }

    public function test_world_gold_is_derived_from_the_spot_ounce_and_the_dollar(): void
    {
        $service = app(MarketPriceService::class);
        $today = CarbonImmutable::today();
        $late = $today->toDateString().' 23:30';

        // The derived rows compete with the seeded placeholders they replace.
        $this->clearReadings(...MarketPriceItem::query()
            ->whereIn('slug', array_keys((array) config('market_prices.derivation.targets')))
            ->get()
            ->all());

        $service->recordQuote([
            'item_id' => MarketPriceItem::query()->where('slug', 'usd')->value('id'),
            'region' => 'yangon',
            'price' => 4000,
            'sell_price' => 4200,
            'recorded_at' => $late,
        ]);
        $service->recordQuote([
            'item_id' => MarketPriceItem::query()->where('slug', 'gold-spot-usd')->value('id'),
            'region' => 'yangon',
            'price' => 2000,
            'recorded_at' => $late,
        ]);

        $ounce = 31.1034768;
        $expected = [
            'gold-world-ounce' => (int) round(2000 * 4200),
            'gold-world-gram' => (int) round(2000 * 4200 / $ounce),
            'gold-world-kyattha' => (int) round(2000 * 4200 * 16.3293 / $ounce),
        ];

        $this->artisan('prices:derive')->assertSuccessful();

        foreach ($expected as $slug => $value) {
            $this->assertSame(
                $value,
                (int) collect($this->getJson('/api/prices/items?q='.urlencode($slug))->assertOk()->json('data'))
                    ->firstWhere('slug', $slug)['price'] ?? 0,
                $slug.' should be the spot ounce times the dollar sell rate at its own weight',
            );
        }

        $before = MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_DERIVED)->count();
        $this->artisan('prices:derive')->assertSuccessful();
        $this->assertSame($before, MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_DERIVED)->count(), 'unchanged inputs write nothing new');
    }

    public function test_derivation_reports_the_readings_it_used_and_refuses_an_empty_spot(): void
    {
        MarketPriceItem::query()->where('slug', 'gold-spot-usd')->delete();

        $this->artisan('prices:derive')->assertFailed();
        $this->assertSame(0, MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_DERIVED)->count());
    }

    public function test_a_price_feed_on_an_unlisted_host_is_refused_before_it_is_read(): void
    {
        config(['market_prices.feed' => ['enabled' => true, 'url' => 'https://prices.example.test/gold.json', 'key' => '']]);
        Http::fake();

        $this->artisan('prices:feed')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseMissing('harvest_sources', ['slug' => 'market-price-feed']);
    }

    public function test_a_configured_price_feed_becomes_a_reviewable_harvest_source(): void
    {
        config([
            'market_prices.feed' => ['enabled' => true, 'url' => 'https://prices.example.test/gold.json?apikey=', 'key' => 'secret'],
            'harvest.hosts' => ['prices.example.test'],
        ]);
        Http::fake(['prices.example.test/*' => Http::response(['data' => [[
            'name' => 'Diesel',
            'region' => 'yangon',
            'price' => 2100,
            'sell_price' => 2200,
            'date' => CarbonImmutable::today()->toDateString(),
            'time' => CarbonImmutable::today()->toDateString().' 15:30',
        ]]], 200)]);

        $this->artisan('prices:feed')->assertSuccessful();

        $source = HarvestSource::query()->where('slug', 'market-price-feed')->firstOrFail();
        $this->assertSame(HarvestTargets::MARKET_PRICE, $source->target);
        $this->assertSame(['prices.example.test'], (array) $source->hosts);
        $this->assertTrue((bool) $source->review_required, 'an outside number is a proposal, not a price');
        $this->assertSame(['apikey' => 'secret'], $source->params['query'] ?? null);

        $proposal = HarvestItem::query()->where('harvest_source_id', $source->id)->firstOrFail();
        $this->assertSame(HarvestItem::STATUS_PENDING, $proposal->status);
        $this->assertSame(2200, (int) $proposal->payload['sell_price']);
        $this->assertSame(
            CarbonImmutable::today()->toDateString().' 15:30',
            (string) $proposal->payload['recorded_at'],
        );
        $this->assertSame(0, MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_HARVEST)->count());
    }

    public function test_a_price_feed_that_is_switched_off_says_so_and_writes_nothing(): void
    {
        config(['market_prices.feed' => ['enabled' => false, 'url' => 'https://prices.example.test/gold.json', 'key' => '']]);

        $this->artisan('prices:feed')->assertSuccessful();
        $this->assertDatabaseMissing('harvest_sources', ['slug' => 'market-price-feed']);
    }

    /**
     * Two readings on consecutive days, which is what a movement is measured against.
     *
     * The seeded demo history covers today as well, so a test that asserts what the
     * board compares would be asserting against a seeded reading it cannot see.
     */
    private function movePrice(MarketPriceService $service, MarketPriceItem $item, int $from, int $to): void
    {
        $this->clearReadings($item);

        $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => $from,
            'recorded_on' => CarbonImmutable::yesterday()->toDateString(),
        ]);
        $service->recordQuote([
            'item_id' => $item->id,
            'region' => 'yangon',
            'price' => $to,
            'recorded_on' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    private function clearReadings(MarketPriceItem ...$items): void
    {
        MarketPriceQuote::query()
            ->whereIn('item_id', array_map(static fn (MarketPriceItem $item) => $item->id, $items))
            ->where('region', 'yangon')
            ->delete();
    }
}
