<?php

namespace Tests\Feature;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Economy\Services\DiscoveryService;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DiscoveryReferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketPricesSeeder::class);

        Sanctum::actingAs(User::factory()->create());
    }

    public function test_catalog_exposes_a_reference_group_for_prices_routes_and_words(): void
    {
        $catalog = collect($this->getJson('/api/v1/discover')->assertOk()->json('meta.catalog'));

        $reference = $catalog->firstWhere('key', 'reference');

        $this->assertNotNull($reference, 'The reference group is missing from the discovery catalog.');
        $this->assertSame(
            ['price', 'gold_rate', 'bus_route', 'word'],
            array_column($reference['types'], 'type'),
        );
        $this->assertCount(count(DiscoveryService::GROUPS), $catalog);
    }

    public function test_search_finds_price_entries_with_the_published_quote(): void
    {
        $groups = collect($this->getJson('/api/v1/discover?q=banana')->assertOk()->json('data.groups'));

        $prices = $groups->firstWhere('type', 'price');

        $this->assertNotNull($prices, 'A market price item was not reachable from universal search.');

        $item = $prices['items'][0];

        $this->assertSame('banana', $item['slug']);
        $this->assertSame('price', $item['type']);
        $this->assertSame('MMK', $item['currency']);
        $this->assertGreaterThan(0, $item['amount']);
    }

    public function test_search_finds_dictionary_words_and_bus_lines(): void
    {
        DictionaryEntry::query()->create([
            'word' => 'Ledgerly',
            'myanmar' => 'စာရင်းစာအုပ်',
            'pronunciation' => 'lej-er-lee',
            'part_of_speech' => 'noun',
            'definition' => 'A word seeded by the discovery suite.',
            'category' => 'business',
            'is_featured' => true,
        ]);

        BusRoute::query()->create([
            'line_number' => '999',
            'origin' => 'Sule',
            'destination' => 'Insein',
            'fare' => 300,
            'service_start' => '05:30',
            'service_end' => '21:00',
            'stops' => ['Sule', 'Hledan', 'Insein'],
            'is_active' => true,
        ]);

        $wordGroups = collect($this->getJson('/api/v1/discover?q=ledgerly')->assertOk()->json('data.groups'));
        $words = $wordGroups->firstWhere('type', 'word');

        $this->assertNotNull($words, 'A dictionary word was not reachable from universal search.');
        $this->assertSame('Ledgerly', $words['items'][0]['title']);
        $this->assertSame('စာရင်းစာအုပ်', $words['items'][0]['subtitle']);
        $this->assertContains('Business', $words['items'][0]['meta']);
        $this->assertGreaterThan(0, $words['items'][0]['id']);

        $routeGroups = collect($this->getJson('/api/v1/discover?q=insein')->assertOk()->json('data.groups'));
        $routes = $routeGroups->firstWhere('type', 'bus_route');

        $this->assertNotNull($routes, 'A bus line was not reachable from universal search.');

        $route = $routes['items'][0];

        $this->assertSame('Line 999', $route['title']);
        $this->assertSame('Sule → Insein', $route['subtitle']);
        $this->assertSame(300, $route['amount']);
        $this->assertSame('MMK', $route['currency']);
        $this->assertContains('3 stops', $route['meta']);
    }

    public function test_the_reference_group_filters_out_every_other_type(): void
    {
        $types = collect(
            $this->getJson('/api/v1/discover?q=banana&group=reference')->assertOk()->json('data.groups'),
        )->pluck('type')->all();

        $this->assertSame(['price'], $types);

        $this->getJson('/api/v1/discover?q=banana&types=word,bus_route')->assertOk()
            ->assertJsonPath('data.total', 0);
    }
}
