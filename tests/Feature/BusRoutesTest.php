<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use Database\Seeders\BusRoutesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusRoutesTest extends TestCase
{
    use RefreshDatabase;

    private function busRoute(array $attributes = []): BusRoute
    {
        return BusRoute::query()->create(array_merge([
            'line_number' => '1',
            'origin' => 'Sule',
            'destination' => 'Hlaing',
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    public function test_routes_list_only_active_lines_in_display_order(): void
    {
        $second = $this->busRoute([
            'line_number' => '2',
            'origin' => 'A',
            'destination' => 'B',
            'position' => 1,
        ]);
        $first = $this->busRoute([
            'line_number' => '1',
            'origin' => 'C',
            'destination' => 'D',
            'position' => 0,
        ]);
        $this->busRoute(['line_number' => '3', 'is_active' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.0.line_number', '1');
    }

    public function test_routes_can_be_searched_by_line_or_place(): void
    {
        $matching = $this->busRoute([
            'line_number' => '12',
            'origin' => 'Sule',
            'destination' => 'Insein',
        ]);
        $this->busRoute([
            'line_number' => '43',
            'origin' => 'Thilawa',
            'destination' => 'Sule',
            'position' => 1,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=12')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matching->id);

        $this->getJson('/api/v1/bus-routes?q=sule')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/bus-routes?q=missing')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_every_search_term_must_match(): void
    {
        $match = $this->busRoute([
            'line_number' => '12',
            'origin' => 'Sule',
            'destination' => 'Insein',
        ]);
        $this->busRoute([
            'line_number' => '12',
            'origin' => 'Sule',
            'destination' => 'Hlaing',
            'position' => 1,
        ]);
        $this->busRoute([
            'line_number' => '43',
            'origin' => 'Sule',
            'destination' => 'Thilawa',
            'position' => 2,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=12+insein')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id);

        $this->getJson('/api/v1/bus-routes?q=++sule++')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_search_matches_stop_lists_and_notes(): void
    {
        $stopMatch = $this->busRoute([
            'line_number' => '31',
            'origin' => 'A',
            'destination' => 'B',
            'stops' => ['A', 'Insein Market', 'B'],
        ]);
        $noteMatch = $this->busRoute([
            'line_number' => '32',
            'origin' => 'C',
            'destination' => 'D',
            'notes' => 'Runs past Shwedagon Pagoda.',
            'position' => 1,
        ]);
        $this->busRoute(['line_number' => '33', 'origin' => 'E', 'destination' => 'F', 'position' => 2]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=insein')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $stopMatch->id);

        $this->getJson('/api/v1/bus-routes?q=shwedagon')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $noteMatch->id);
    }

    public function test_line_number_matches_rank_first(): void
    {
        $exact = $this->busRoute(['line_number' => '12', 'position' => 9]);
        $prefix = $this->busRoute(['line_number' => '123', 'position' => 8]);
        $other = $this->busRoute(['line_number' => '912', 'position' => 1]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=12')
            ->assertOk()
            ->assertJsonPath('data.0.id', $exact->id)
            ->assertJsonPath('data.1.id', $prefix->id)
            ->assertJsonPath('data.2.id', $other->id);
    }

    public function test_search_treats_wildcards_literally(): void
    {
        $percent = $this->busRoute([
            'line_number' => '90',
            'origin' => 'A%B',
            'destination' => 'C',
        ]);
        $this->busRoute([
            'line_number' => '91',
            'origin' => 'AXB',
            'destination' => 'C',
            'position' => 1,
        ]);
        $underscore = $this->busRoute([
            'line_number' => '92',
            'origin' => 'A_B',
            'destination' => 'C',
            'position' => 2,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=%25')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $percent->id);

        $this->getJson('/api/v1/bus-routes?q=_')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $underscore->id);
    }

    public function test_list_includes_pagination_metadata(): void
    {
        for ($line = 1; $line <= 3; $line++) {
            $this->busRoute([
                'line_number' => (string) $line,
                'position' => $line,
            ]);
        }

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?limit=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.limit', 2)
            ->assertJsonPath('meta.returned', 2)
            ->assertJsonPath('meta.has_more', true);

        $this->getJson('/api/v1/bus-routes?limit=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.returned', 1)
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_list_validates_query_parameters(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?limit=201')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_error')
            ->assertJsonStructure(['error' => ['details' => ['limit']]]);

        $this->getJson('/api/v1/bus-routes?limit=0')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-routes?page=0')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-routes?q='.str_repeat('a', 101))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['q']]]);
    }

    public function test_detail_returns_stops_notes_and_sibling_variants(): void
    {
        $route = $this->busRoute([
            'line_number' => '7',
            'origin' => 'A',
            'destination' => 'B',
            'fare' => 600,
            'service_start' => '05:00',
            'service_end' => '21:30',
            'stops' => ['A', 'Market', 'B'],
            'notes' => 'Night buses stop early.',
        ]);

        $sibling = $this->busRoute([
            'line_number' => '7',
            'origin' => 'A',
            'destination' => 'C',
            'position' => 1,
        ]);
        $this->busRoute([
            'line_number' => '7',
            'origin' => 'A',
            'destination' => 'D',
            'position' => 2,
            'is_active' => false,
        ]);
        $this->busRoute([
            'line_number' => '8',
            'origin' => 'A',
            'destination' => 'B',
            'position' => 3,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/'.$route->id)
            ->assertOk()
            ->assertJsonPath('data.id', $route->id)
            ->assertJsonPath('data.fare', 600)
            ->assertJsonPath('data.service_start', '05:00')
            ->assertJsonPath('data.stop_count', 3)
            ->assertJsonPath('data.has_details', true)
            ->assertJsonPath('data.stops', ['A', 'Market', 'B'])
            ->assertJsonPath('data.notes', 'Night buses stop early.')
            ->assertJsonCount(1, 'data.variants')
            ->assertJsonPath('data.variants.0.id', $sibling->id);

        $this->getJson('/api/v1/bus-routes')
            ->assertOk()
            ->assertJsonMissingPath('data.0.stops')
            ->assertJsonMissingPath('data.0.notes')
            ->assertJsonPath('data.0.stop_count', 3)
            ->assertJsonPath('data.0.has_details', true);
    }

    public function test_detail_of_a_route_without_details_stays_null(): void
    {
        $route = $this->busRoute();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/'.$route->id)
            ->assertOk()
            ->assertJsonPath('data.fare', null)
            ->assertJsonPath('data.stops', [])
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.stop_count', 0)
            ->assertJsonPath('data.has_details', false)
            ->assertJsonCount(0, 'data.variants');
    }

    public function test_detail_returns_normalised_stop_details(): void
    {
        $route = $this->busRoute([
            'stops' => ['A', 'B'],
            'notes' => null,
        ]);
        $route->forceFill([
            'stop_details' => [
                ['name' => 'A', 'road' => 'Road 1', 'township' => 'Town', 'lat' => '16.5', 'lng' => '96.2', 'name_en' => ''],
                ['name' => 'B', 'name_en' => 'Bee'],
                null,
                ['name' => '   '],
            ],
        ])->save();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/'.$route->id)
            ->assertOk()
            ->assertJsonCount(2, 'data.stop_details')
            ->assertJsonPath('data.stop_details.0', [
                'name' => 'A',
                'road' => 'Road 1',
                'township' => 'Town',
                'lat' => 16.5,
                'lng' => 96.2,
            ])
            ->assertJsonPath('data.stop_details.1', [
                'name' => 'B',
                'name_en' => 'Bee',
            ]);
    }

    public function test_stop_details_stand_in_for_a_missing_stop_list(): void
    {
        $route = $this->busRoute(['stops' => null]);
        $route->forceFill([
            'stop_details' => [
                ['name' => 'Alpha'],
                ['name' => 'Bravo'],
            ],
        ])->save();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/'.$route->id)
            ->assertOk()
            ->assertJsonPath('data.stops', ['Alpha', 'Bravo'])
            ->assertJsonPath('data.stop_count', 2)
            ->assertJsonPath('data.has_details', true);
    }

    public function test_search_matches_stop_detail_roads_and_names(): void
    {
        $route = $this->busRoute(['line_number' => '44']);
        $route->forceFill([
            'stop_details' => [
                ['name' => 'A', 'name_en' => 'Sule Pagoda', 'road' => 'Maha Bandula Road'],
            ],
        ])->save();

        $this->busRoute(['line_number' => '45', 'position' => 1]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes?q=pagoda')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $route->id);

        $this->getJson('/api/v1/bus-routes?q=bandula')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $route->id);
    }

    public function test_hidden_and_unknown_routes_return_not_found(): void
    {
        $hidden = $this->busRoute(['is_active' => false]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/'.$hidden->id)->assertNotFound();
        $this->getJson('/api/v1/bus-routes/999999')->assertNotFound();
    }

    public function test_bus_routes_require_authentication(): void
    {
        $route = $this->busRoute();

        $this->getJson('/api/v1/bus-routes')->assertUnauthorized();
        $this->getJson('/api/v1/bus-routes/'.$route->id)->assertUnauthorized();
    }

    public function test_seeded_routes_carry_the_standard_ybs_fare(): void
    {
        $this->seed(BusRoutesSeeder::class);

        $this->assertGreaterThan(100, BusRoute::query()->active()->count());
        $this->assertSame(0, BusRoute::query()
            ->whereNull('fare')
            ->orWhere('fare', '<>', 400)
            ->count());
    }

    public function test_reseeding_keeps_a_fare_an_admin_already_set(): void
    {
        $this->seed(BusRoutesSeeder::class);

        $route = BusRoute::query()->orderBy('position')->firstOrFail();
        $route->update(['fare' => 500]);

        $this->seed(BusRoutesSeeder::class);

        $this->assertSame(500, $route->refresh()->fare);
        $this->assertSame(0, BusRoute::query()
            ->whereKeyNot($route->id)
            ->where(fn ($query) => $query->whereNull('fare')->orWhere('fare', '<>', 400))
            ->count());
    }
}
