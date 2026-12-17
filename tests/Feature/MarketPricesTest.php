<?php

namespace Tests\Feature;

use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
        $this->assertCount(3, $gold->json('data'));
        $this->assertSame(3, $gold->json('meta.total'));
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
}
