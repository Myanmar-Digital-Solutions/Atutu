<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusDirectoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array{name: string, name_en?: string, township?: string, road?: string, lat?: float, lng?: float}>  $stops
     */
    private function busRoute(string $line, array $stops, int $position = 0, array $attributes = []): BusRoute
    {
        $route = BusRoute::query()->create(array_merge([
            'line_number' => $line,
            'origin' => $stops[0]['name'],
            'destination' => $stops[count($stops) - 1]['name'],
            'stops' => array_map(static fn (array $stop) => $stop['name'], $stops),
            'position' => $position,
            'is_active' => true,
        ], $attributes));

        $route->forceFill(['stop_details' => $stops])->save();

        return $route;
    }

    private function seedNetwork(): void
    {
        $this->busRoute('10', [
            ['name' => 'ဆူးလေ', 'name_en' => 'Sule', 'township' => 'Kyauktada', 'road' => 'Maha Bandula Road'],
            ['name' => 'ပန်းဆိုးတန်း', 'name_en' => 'Pansodan', 'township' => 'Kyauktada', 'road' => 'Pansodan Road'],
            ['name' => 'အင်းစိန်', 'name_en' => 'Insein', 'township' => 'Insein', 'road' => 'Insein Road'],
        ], 0, ['fare' => 400]);

        $this->busRoute('20', [
            ['name' => 'ဆူးလေ', 'name_en' => 'Sule', 'township' => 'Kyauktada', 'road' => 'Maha Bandula Road'],
            ['name' => 'တာမွေ', 'name_en' => 'Tamwe', 'township' => 'Tamwe', 'road' => 'Tamwe Road'],
        ], 1, ['fare' => 500]);

        $this->busRoute('99', [
            ['name' => 'Hidden Stop', 'township' => 'Hidden Township'],
        ], 2, ['is_active' => false]);
    }

    public function test_directory_groups_stops_by_township_and_summarises_lines_and_roads(): void
    {
        $this->seedNetwork();

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/bus-stops/directory')
            ->assertOk()
            ->assertJsonPath('data.meta.stops', 4)
            ->assertJsonPath('data.meta.townships', 3)
            ->assertJsonPath('data.meta.lines', 2)
            ->assertJsonPath('data.meta.roads', 4)
            ->assertJsonCount(3, 'data.groups');

        $groups = collect($response->json('data.groups'))->keyBy('township');

        $this->assertSame(2, $groups['Kyauktada']['stop_count']);
        $this->assertSame(2, $groups['Kyauktada']['line_count']);
        $this->assertSame(['10', '20'], $groups['Kyauktada']['lines']);
        $this->assertSame('ဆူးလေ', $groups['Kyauktada']['most_served']['name']);
        $this->assertSame(2, $groups['Kyauktada']['most_served']['line_count']);
        $this->assertContains('Maha Bandula Road', $groups['Kyauktada']['roads']);
        $this->assertSame(1, $groups['Insein']['stop_count']);
        $this->assertSame(1, $groups['Tamwe']['stop_count']);

        $this->assertNotContains('Hidden Township', $groups->keys()->all());
    }

    public function test_directory_search_matches_stop_township_road_and_line(): void
    {
        $this->seedNetwork();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops/directory?q=sule')
            ->assertOk()
            ->assertJsonPath('data.meta.stops', 1)
            ->assertJsonPath('data.meta.townships', 1)
            ->assertJsonPath('data.groups.0.stops.0.name', 'ဆူးလေ');

        $this->getJson('/api/v1/bus-stops/directory?q=kyauktada')
            ->assertOk()
            ->assertJsonPath('data.meta.stops', 2)
            ->assertJsonPath('data.meta.townships', 1);

        $this->getJson('/api/v1/bus-stops/directory?q=pansodan')
            ->assertOk()
            ->assertJsonPath('data.meta.stops', 1)
            ->assertJsonPath('data.groups.0.stops.0.name', 'ပန်းဆိုးတန်း');

        $this->getJson('/api/v1/bus-stops/directory?q=10')
            ->assertOk()
            ->assertJsonPath('data.meta.stops', 3)
            ->assertJsonPath('data.meta.lines', 2);
    }

    public function test_network_summary_counts_active_routes_stops_and_fares(): void
    {
        $this->seedNetwork();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-network')
            ->assertOk()
            ->assertJsonPath('data.routes', 2)
            ->assertJsonPath('data.lines', 2)
            ->assertJsonPath('data.stops', 4)
            ->assertJsonPath('data.townships', 3)
            ->assertJsonPath('data.roads', 4)
            ->assertJsonPath('data.fare_min', 400)
            ->assertJsonPath('data.fare_max', 500);
    }

    public function test_directory_validates_the_search_term(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops/directory?q='.str_repeat('a', 81))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['q']]]);
    }

    public function test_directory_and_network_require_authentication(): void
    {
        $this->getJson('/api/v1/bus-stops/directory')->assertUnauthorized();
        $this->getJson('/api/v1/bus-network')->assertUnauthorized();
    }
}
