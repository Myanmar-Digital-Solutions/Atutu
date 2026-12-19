<?php

namespace Tests\Feature;

use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Shop\Models\Product;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The newer marketplaces are reachable from the same universal search as the
 * first fifteen, and each one hides what its own module hides.
 */
class DiscoveryCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
    }

    private function group(string $type, string $term = 'Zephyr'): array
    {
        $groups = collect(
            $this->getJson('/api/v1/discover?'.http_build_query(['q' => $term, 'types' => $type]))->assertOk()->json('data.groups'),
        );

        $found = $groups->firstWhere('type', $type);
        $this->assertNotNull($found, "The {$type} type did not answer universal search.");

        return $found;
    }

    private function product(array $attributes): Product
    {
        $uid = Str::lower(Str::random(8));

        return Product::query()->create(array_merge([
            'name' => 'Product '.$uid,
            'slug' => 'product-'.$uid,
            'sku' => 'SKU-'.Str::upper($uid),
            'product_type' => Product::TYPE_PHYSICAL,
            'price' => 12000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'track_stock' => false,
            'is_active' => true,
        ], $attributes));
    }

    public function test_the_catalog_lists_every_new_marketplace_type_in_its_group(): void
    {
        $catalog = collect($this->getJson('/api/v1/discover')->assertOk()->json('meta.catalog'));

        $this->assertCount(6, $catalog);

        $business = collect($catalog->firstWhere('key', 'business')['types'])->pluck('type')->all();
        $places = collect($catalog->firstWhere('key', 'places')['types'])->pluck('type')->all();
        $reference = collect($catalog->firstWhere('key', 'reference')['types'])->pluck('type')->all();
        $creator = collect($catalog->firstWhere('key', 'creator')['types'])->pluck('type')->all();

        $this->assertContains('trade_offer', $business);
        $this->assertContains('dining', $places);
        $this->assertContains('cinema', $places);
        $this->assertContains('meetup', $places);
        $this->assertContains('gold_rate', $reference);
        $this->assertContains('music', $creator);
        $this->assertContains('ebook', $creator);
        $this->assertContains('series', $creator);
    }

    public function test_dining_search_finds_only_published_venues(): void
    {
        DiningVenue::query()->create([
            'slug' => 'zephyr-dining-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Kitchen',
            'cuisine' => 'Burmese',
            'address' => '1 Pansodan Street',
            'city' => 'Yangon',
            'deposit_amount' => 20000,
            'currency' => 'ATT',
            'status' => DiningVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
        DiningVenue::query()->create([
            'slug' => 'zephyr-draft-dining-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Draft Kitchen',
            'cuisine' => 'Burmese',
            'address' => '2 Pansodan Street',
            'city' => 'Yangon',
            'status' => DiningVenue::STATUS_DRAFT,
        ]);

        $group = $this->group('dining');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Kitchen', $group['items'][0]['title']);
        $this->assertSame(20000, $group['items'][0]['amount']);
    }

    public function test_cinema_search_finds_only_published_venues(): void
    {
        CinemaVenue::query()->create([
            'slug' => 'zephyr-cinema-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Cineplex',
            'address' => '10 Sule Road',
            'city' => 'Yangon',
            'screen_count' => 4,
            'currency' => 'ATT',
            'status' => CinemaVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
        CinemaVenue::query()->create([
            'slug' => 'zephyr-draft-cinema-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Draft Cinema',
            'address' => '11 Sule Road',
            'city' => 'Yangon',
            'status' => CinemaVenue::STATUS_SUSPENDED,
        ]);

        $group = $this->group('cinema');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Cineplex', $group['items'][0]['title']);
        $this->assertContains('4 screens', $group['items'][0]['meta']);
    }

    public function test_meetup_search_finds_only_published_upcoming_events(): void
    {
        $owner = User::factory()->create();
        $group = MeetupGroup::query()->create([
            'slug' => 'zephyr-runners-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Runners',
            'owner_user_id' => $owner->id,
            'category' => 'sports',
            'city' => 'Yangon',
            'status' => MeetupGroup::STATUS_ACTIVE,
        ]);

        MeetupEvent::query()->create([
            'group_id' => $group->id,
            'organizer_user_id' => $owner->id,
            'title' => 'Zephyr Lap Night',
            'category' => 'sports',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(2),
            'venue_name' => 'Kandawgyi',
            'city' => 'Yangon',
            'status' => MeetupEvent::STATUS_PUBLISHED,
        ]);
        MeetupEvent::query()->create([
            'group_id' => $group->id,
            'organizer_user_id' => $owner->id,
            'title' => 'Zephyr Draft Meetup',
            'starts_at' => now()->addDays(3),
            'status' => MeetupEvent::STATUS_DRAFT,
        ]);

        $found = $this->group('meetup');

        $this->assertSame(1, $found['count']);
        $this->assertSame('Zephyr Lap Night', $found['items'][0]['title']);
        $this->assertSame('Kandawgyi · Yangon', $found['items'][0]['subtitle']);
    }

    public function test_ebook_search_finds_only_visible_books(): void
    {
        $this->product([
            'name' => 'Zephyr Novel',
            'product_type' => Product::TYPE_EBOOK,
            'author_name' => 'Daw Hla',
            'description' => 'A story from the delta.',
        ]);
        $this->product([
            'name' => 'Zephyr Hidden Novel',
            'product_type' => Product::TYPE_EBOOK,
            'is_active' => false,
        ]);
        $this->product([
            'name' => 'Zephyr Pending Novel',
            'product_type' => Product::TYPE_EBOOK,
            'submission_status' => Product::SUBMISSION_PENDING,
        ]);

        $group = $this->group('ebook');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Novel', $group['items'][0]['title']);
        $this->assertSame('Daw Hla', $group['items'][0]['subtitle']);
    }

    public function test_series_search_finds_only_active_series_on_visible_products(): void
    {
        $product = $this->product([
            'name' => 'Zephyr Serial',
            'product_type' => Product::TYPE_EBOOK,
            'author_name' => 'U Mya',
        ]);
        $hidden = $this->product([
            'name' => 'Zephyr Hidden Serial',
            'product_type' => Product::TYPE_EBOOK,
            'is_active' => false,
        ]);

        EBookSeries::query()->create([
            'product_id' => $product->id,
            'slug' => 'zephyr-serial-'.Str::lower(Str::random(6)),
            'kind' => EBookSeries::KIND_SERIES,
            'cadence' => EBookSeries::CADENCE_DAILY,
            'summary' => 'A novel in parts from the river.',
            'free_episodes' => 2,
            'is_active' => true,
        ]);
        EBookSeries::query()->create([
            'product_id' => $hidden->id,
            'slug' => 'zephyr-hidden-series-'.Str::lower(Str::random(6)),
            'kind' => EBookSeries::KIND_SERIES,
            'cadence' => EBookSeries::CADENCE_DAILY,
            'summary' => 'Zephyr hidden run.',
            'is_active' => true,
        ]);

        $group = $this->group('series');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Serial', $group['items'][0]['title']);
        $this->assertContains('2 free episodes', $group['items'][0]['meta']);
    }

    public function test_music_search_finds_only_visible_tracks(): void
    {
        $this->product([
            'name' => 'Zephyr Theme',
            'product_type' => Product::TYPE_MUSIC,
            'description' => 'An original score.',
        ]);
        $this->product([
            'name' => 'Zephyr Draft Theme',
            'product_type' => Product::TYPE_MUSIC,
            'is_active' => false,
        ]);

        $group = $this->group('music');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Theme', $group['items'][0]['title']);
        $this->assertContains('Music track', $group['items'][0]['meta']);
    }

    public function test_gold_rate_search_answers_only_from_the_gold_grades(): void
    {
        $this->seed(MarketPricesSeeder::class);

        $gold = $this->group('gold_rate', 'Akyaung');

        $this->assertSame(1, $gold['count']);
        $this->assertSame('gold-24k', $gold['items'][0]['slug']);
        $this->assertSame('gold_rate', $gold['items'][0]['type']);
        $this->assertGreaterThan(0, $gold['items'][0]['amount']);

        $goldOnly = $this->group('gold_rate', 'gold');
        foreach ($goldOnly['items'] as $item) {
            $this->assertStringStartsWith('gold-', $item['slug']);
        }
    }

    public function test_trade_offer_search_finds_only_visible_trade_listings(): void
    {
        $seller = User::factory()->create();

        $visible = TradeListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Zephyr Rice Offer',
            'slug' => 'zephyr-rice-'.uniqid(),
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'quantity' => 500,
            'unit' => 'bag',
            'price' => 72000,
            'currency' => 'ATT',
            'location' => 'Yangon',
            'status' => TradeListing::STATUS_ACTIVE,
        ]);
        TradeListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Zephyr Closed Offer',
            'slug' => 'zephyr-closed-'.uniqid(),
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'price' => 72000,
            'currency' => 'ATT',
            'location' => 'Yangon',
            'status' => TradeListing::STATUS_CLOSED,
        ]);
        TradeListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Zephyr Expired Offer',
            'slug' => 'zephyr-expired-'.uniqid(),
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'price' => 72000,
            'currency' => 'ATT',
            'location' => 'Yangon',
            'expires_at' => now()->subDay(),
            'status' => TradeListing::STATUS_ACTIVE,
        ]);

        $group = $this->group('trade_offer');

        $this->assertSame(1, $group['count']);
        $this->assertSame('Zephyr Rice Offer', $group['items'][0]['title']);
        $this->assertSame($visible->id, $group['items'][0]['id']);
        $this->assertContains('Offer', $group['items'][0]['meta']);
    }
}
