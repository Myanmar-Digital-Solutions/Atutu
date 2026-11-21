<?php

namespace Tests\Feature;

use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Weather\Console\Commands\MonitorHazards;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tile lines that carry the data members actually plan around: the price of
 * fuel, what is within walking distance, what they earned this month.
 */
class MiniAppUsefulStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MiniAppsSeeder::class);
    }

    public function test_market_prices_shows_the_latest_reference_price_with_its_age(): void
    {
        $category = MarketPriceCategory::query()->create([
            'slug' => 'fuel',
            'name' => 'Fuel',
            'is_active' => true,
        ]);

        $diesel = MarketPriceItem::query()->create([
            'category_id' => $category->id,
            'slug' => 'diesel',
            'name' => 'Diesel',
            'unit' => 'litre',
            'is_active' => true,
        ]);

        MarketPriceQuote::query()->create([
            'item_id' => $diesel->id,
            'region' => 'yangon',
            'price' => 2800,
            'shop_name' => 'Hledan Market',
            'source' => MarketPriceQuote::SOURCE_ADMIN,
            'status' => MarketPriceQuote::STATUS_APPROVED,
            'recorded_on' => today()->subDay()->toDateString(),
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('Diesel 2,800 Ks · 1d', $data['market-prices']['label']);
        $this->assertSame('neutral', $data['market-prices']['tone']);
    }

    public function test_nearby_counts_places_inside_the_walking_radius(): void
    {
        $user = User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]);

        $this->business(['name' => 'Near Cafe', 'latitude' => 16.7750, 'longitude' => 96.1598]);
        $this->business(['name' => 'Far Cafe', 'latitude' => 21.9588, 'longitude' => 96.0891]);

        Sanctum::actingAs($user);

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('1 place within 5 km', $data['nearby']['label']);
    }

    public function test_locations_names_the_nearest_area(): void
    {
        Area::query()->create([
            'name' => 'Downtown',
            'slug' => 'downtown',
            'city' => 'Yangon',
            'latitude' => 16.7746,
            'longitude' => 96.1594,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]));

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('Downtown · 1 km', $data['locations']['label']);
    }

    public function test_bus_guide_names_the_cheapest_fare(): void
    {
        BusRoute::query()->create([
            'line_number' => 'YBS-1',
            'origin' => 'Hledan',
            'destination' => 'Sule',
            'fare' => 300,
            'is_active' => true,
        ]);

        BusRoute::query()->create([
            'line_number' => 'YBS-2',
            'origin' => 'Kamayut',
            'destination' => 'Downtown',
            'fare' => 500,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('2 routes from Ks 300', $data['bus-guide']['label']);
    }

    public function test_income_totals_this_months_ledger_earnings(): void
    {
        $user = User::factory()->create();

        IncomeProfile::query()->create([
            'user_id' => $user->id,
            'headline' => 'Ava',
            'is_public' => false,
            'show_amounts' => false,
            'currency' => 'ATT',
        ]);

        app(WalletService::class)->credit($user, 5000, WalletTransaction::REASON_HIRE_EARNING);

        Sanctum::actingAs($user);

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('5,000 ATT this month', $data['income']['label']);
        $this->assertSame('positive', $data['income']['tone']);
    }

    public function test_lost_and_found_counts_open_posts_nearby(): void
    {
        LostFoundPost::query()->create([
            'number' => 'LF-2001',
            'user_id' => User::factory()->create()->id,
            'type' => LostFoundPost::TYPE_LOST,
            'category' => 'phone',
            'title' => 'Lost phone near Hledan',
            'description' => 'Black phone in a blue case.',
            'location_label' => 'Hledan',
            'latitude' => 16.7750,
            'longitude' => 96.1598,
            'status' => LostFoundPost::STATUS_OPEN,
        ]);

        LostFoundPost::query()->create([
            'number' => 'LF-2002',
            'user_id' => User::factory()->create()->id,
            'type' => LostFoundPost::TYPE_LOST,
            'category' => 'keys',
            'title' => 'Lost keys in Mandalay',
            'description' => 'A single brass key.',
            'location_label' => 'Mandalay',
            'latitude' => 21.9588,
            'longitude' => 96.0891,
            'status' => LostFoundPost::STATUS_OPEN,
        ]);

        Sanctum::actingAs(User::factory()->create([
            'location_lat' => 16.7746,
            'location_lng' => 96.1594,
        ]));

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('1 open post nearby', $data['lost-found']['label']);
        $this->assertSame(1, $data['lost-found']['badge']);
    }

    public function test_weather_reads_the_monitored_alert_summary(): void
    {
        Cache::put(MonitorHazards::CACHE_KEY, [
            'generated_at' => now()->toIso8601String(),
            'cities' => [
                'yangon' => [
                    'name' => 'Yangon',
                    'alerts' => ['danger' => 0, 'warning' => 1, 'watch' => 1, 'total' => 2],
                    'source' => 'live',
                ],
            ],
        ], 3600);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('2 alerts · Yangon', $data['weather']['label']);
        $this->assertSame('warning', $data['weather']['tone']);
    }

    public function test_weather_reports_calm_when_the_monitored_city_is_clear(): void
    {
        Cache::put(MonitorHazards::CACHE_KEY, [
            'generated_at' => now()->toIso8601String(),
            'cities' => [
                'naypyidaw' => [
                    'name' => 'Naypyidaw',
                    'alerts' => ['danger' => 0, 'warning' => 0, 'watch' => 0, 'total' => 0],
                    'source' => 'live',
                ],
            ],
        ], 3600);

        Sanctum::actingAs(User::factory()->create([
            'location_city' => 'Naypyidaw',
        ]));

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertSame('No alerts · Naypyidaw', $data['weather']['label']);
        $this->assertSame('positive', $data['weather']['tone']);
    }

    private function business(array $attributes = []): Business
    {
        return Business::query()->create(array_merge([
            'name' => 'Status Test Place',
            'slug' => 'status-test-place-'.uniqid(),
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ], $attributes));
    }
}
