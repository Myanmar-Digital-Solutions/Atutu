<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusJourneyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: float, 4: float}>  $stops
     */
    private function busRoute(string $line, array $stops, int $position = 0, array $attributes = []): BusRoute
    {
        $route = BusRoute::query()->create(array_merge([
            'line_number' => $line,
            'origin' => $stops[0][0],
            'destination' => $stops[count($stops) - 1][0],
            'stops' => array_map(static fn (array $stop) => $stop[0], $stops),
            'position' => $position,
            'is_active' => true,
        ], $attributes));

        $route->forceFill([
            'stop_details' => array_map(static fn (array $stop) => [
                'name' => $stop[0],
                'name_en' => $stop[1],
                'township' => $stop[2],
                'lat' => $stop[3],
                'lng' => $stop[4],
            ], $stops),
        ])->save();

        return $route;
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(string $from, string $to, ?string $time = null): array
    {
        $query = 'from='.urlencode($from).'&to='.urlencode($to);

        if ($time !== null) {
            $query .= '&time='.urlencode($time);
        }

        return $this->getJson('/api/v1/bus-routes/plan?'.$query)
            ->assertOk()
            ->json('data');
    }

    private function stopDetail(string $name): TestResponse
    {
        return $this->getJson('/api/v1/bus-stops/detail?name='.urlencode($name));
    }

    public function test_stop_suggestions_match_names_townships_and_lines(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ]);
        $this->busRoute('20', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
        ], 1);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops?q=sule')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'ဆူးလေ')
            ->assertJsonPath('data.0.route_count', 2)
            ->assertJsonPath('data.0.lat', 16.7745)
            ->assertJsonPath('data.0.lines', ['10', '20']);

        $this->getJson('/api/v1/bus-stops?q='.urlencode('ဆူးလေ'))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'ဆူးလေ');

        $this->getJson('/api/v1/bus-stops?q=insein')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'အင်းစိန်');
    }

    public function test_plan_finds_a_direct_line_in_travel_order(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['ပန်းဆိုးတန်း', 'Pansodan', 'Kyauktada', 16.7760, 96.1600],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ], 0, ['fare' => 500, 'service_start' => '05:00', 'service_end' => '21:00']);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('Sule', 'Insein');

        $this->assertSame('ဆူးလေ', $data['from']['name']);
        $this->assertSame('အင်းစိန်', $data['to']['name']);
        $this->assertNotEmpty($data['options']);

        $direct = $data['options'][0];
        $this->assertSame(0, $direct['transfers']);
        $this->assertSame(2, $direct['ride_stops']);
        $this->assertSame(500, $direct['fare']);
        $this->assertNotNull($direct['distance_km']);
        $this->assertCount(1, $direct['legs']);

        $leg = $direct['legs'][0];
        $this->assertSame('10', $leg['route']['line_number']);
        $this->assertSame('ဆူးလေ', $leg['board']['name']);
        $this->assertSame('အင်းစိန်', $leg['alight']['name']);
        $this->assertCount(3, $leg['stops']);
        $this->assertFalse($leg['reversed']);
        $this->assertCount(3, $leg['path']);
        $this->assertSame([16.7745, 96.1583], $direct['path'][0]);
    }

    public function test_plan_joins_two_lines_at_a_shared_stop(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
        ]);
        $this->busRoute('20', [
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
            ['ဒဂုံ', 'Dagon', 'Dagon', 16.8000, 96.1800],
            ['မရမ်းကုန်း', 'Mayangone', 'Mayangone', 16.8550, 96.1350],
        ], 1);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('ဆူးလေ', 'မရမ်းကုန်း');
        $this->assertNotEmpty($data['options']);

        $option = $data['options'][0];
        $this->assertSame(1, $option['transfers']);
        $this->assertSame(3, $option['ride_stops']);
        $this->assertCount(2, $option['legs']);
        $this->assertSame('10', $option['legs'][0]['route']['line_number']);
        $this->assertSame('20', $option['legs'][1]['route']['line_number']);
        $this->assertSame('တာမွေ', $option['legs'][0]['alight']['name']);
        $this->assertSame('တာမွေ', $option['legs'][1]['board']['name']);
        $this->assertSame('မရမ်းကုန်း', $option['legs'][1]['alight']['name']);
        $this->assertCount(5, $option['path']);
    }

    public function test_plan_infers_the_return_direction_of_a_listed_line(): void
    {
        $this->busRoute('10', [
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('Sule', 'Tamwe');
        $this->assertNotEmpty($data['options']);

        $leg = $data['options'][0]['legs'][0];
        $this->assertTrue($leg['reversed']);
        $this->assertSame('ဆူးလေ', $leg['board']['name']);
        $this->assertSame('တာမွေ', $leg['alight']['name']);
        $this->assertSame([16.7745, 96.1583], $data['options'][0]['path'][0]);
    }

    public function test_plan_falls_back_to_two_transfers_when_no_simpler_trip_exists(): void
    {
        $this->busRoute('10', [
            ['Stop A', 'A', 'Town', 16.7000, 96.1000],
            ['Stop B', 'B', 'Town', 16.7200, 96.1200],
        ]);
        $this->busRoute('20', [
            ['Stop B', 'B', 'Town', 16.7200, 96.1200],
            ['Stop C', 'C', 'Town', 16.7400, 96.1400],
        ], 1);
        $this->busRoute('30', [
            ['Stop C', 'C', 'Town', 16.7400, 96.1400],
            ['Stop D', 'D', 'Town', 16.7600, 96.1600],
        ], 2);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('Stop A', 'Stop D');

        $this->assertNotEmpty($data['options']);
        $option = $data['options'][0];
        $this->assertSame(2, $option['transfers']);
        $this->assertCount(3, $option['legs']);
        $this->assertSame(['10', '20', '30'], array_map(
            static fn (array $leg) => $leg['route']['line_number'],
            $option['legs'],
        ));
        $this->assertSame('Stop A', $option['legs'][0]['board']['name']);
        $this->assertSame('Stop B', $option['legs'][0]['alight']['name']);
        $this->assertSame('Stop B', $option['legs'][1]['board']['name']);
        $this->assertSame('Stop C', $option['legs'][1]['alight']['name']);
        $this->assertSame('Stop D', $option['legs'][2]['alight']['name']);
        $this->assertSame(3, $option['ride_stops']);
        $this->assertTrue($option['recommended']);
        $this->assertCount(6, $option['path']);
    }

    public function test_plan_reports_duration_and_service_window_status(): void
    {
        $this->busRoute('10', [
            ['Stop A', 'A', 'Town', 16.7000, 96.1000],
            ['Stop B', 'B', 'Town', 16.7200, 96.1200],
            ['Stop C', 'C', 'Town', 16.7400, 96.1400],
        ], 0, [
            'fare' => 500,
            'service_start' => '05:00',
            'service_end' => '21:00',
        ]);
        $this->busRoute('20', [
            ['Night A', 'NA', 'Town', 16.8000, 96.2000],
            ['Night B', 'NB', 'Town', 16.8200, 96.2200],
        ], 1, [
            'service_start' => '22:00',
            'service_end' => '04:30',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $day = $this->plan('Stop A', 'Stop C', '12:00');
        $this->assertSame('12:00', $day['time']);
        $this->assertTrue($day['options'][0]['running']);
        $this->assertTrue($day['options'][0]['legs'][0]['running']);
        $this->assertGreaterThan(0, $day['options'][0]['duration_min']);
        $this->assertGreaterThan(0, $day['options'][0]['legs'][0]['ride_minutes']);

        $late = $this->plan('Stop A', 'Stop C', '22:30');
        $this->assertFalse($late['options'][0]['running']);
        $this->assertFalse($late['options'][0]['legs'][0]['running']);

        $overnight = $this->plan('Night A', 'Night B', '23:30');
        $this->assertTrue($overnight['options'][0]['running']);
        $this->assertTrue($overnight['options'][0]['legs'][0]['running']);
    }

    public function test_nearby_stops_are_sorted_filtered_and_limited(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['ပန်းဆိုးတန်း', 'Pansodan', 'Kyauktada', 16.7760, 96.1600],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ]);
        $this->busRoute('20', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
        ], 1);

        BusRoute::query()->create([
            'line_number' => '99',
            'origin' => 'No Coord',
            'destination' => 'Elsewhere',
            'stops' => ['No Coord', 'Elsewhere'],
            'position' => 2,
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7745&lng=96.1583&radius=2&limit=5')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'ဆူးလေ')
            ->assertJsonPath('data.0.distance_km', 0)
            ->assertJsonPath('data.1.name', 'ပန်းဆိုးတန်း')
            ->assertJsonPath('data.1.lines', ['10']);

        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7745&lng=96.1583&radius=20&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'ဆူးလေ');

        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7745&lng=96.1583&radius=20&limit=10')
            ->assertOk()
            ->assertJsonCount(4, 'data');
    }

    public function test_nearby_stops_validate_the_query_parameters(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops/nearby')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['lat', 'lng']]]);

        $this->getJson('/api/v1/bus-stops/nearby?lat=91&lng=96')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7&lng=96&radius=0')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7&lng=96&limit=31')
            ->assertUnprocessable();
    }

    public function test_popular_stops_group_variants_and_rank_the_busiest_hubs(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['ကျောင်းရှေ့', 'School Front', 'Hlaing', 16.8500, 96.1200],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ]);
        $this->busRoute('20', [
            ['ဆူးလေ(ပန်းခြံ)', 'Sule Garden', 'Kyauktada', 16.7746, 96.1584],
            ['ကျောင်းရှေ့', 'School Front', 'Hlaing', 16.8500, 96.1200],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ], 1);
        $this->busRoute('30', [
            ['ဆူးလေ(မြို့တော်ခန်းမ)', 'Sule City Hall', 'Kyauktada', 16.7747, 96.1585],
            ['ကျောင်းရှေ့', 'School Front', 'Hlaing', 16.8500, 96.1200],
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
        ], 2);
        $this->busRoute('40', [
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
            ['ကျောင်းရှေ့', 'School Front', 'Hlaing', 16.8500, 96.1200],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ], 3);
        $this->busRoute('50', [
            ['ဆူးလေ(ပန်းခြံ)', 'Sule Garden', 'Kyauktada', 16.7746, 96.1584],
            ['ကျောင်းရှေ့', 'School Front', 'Hlaing', 16.8500, 96.1200],
            ['ဒဂုံ', 'Dagon', 'Dagon', 16.8000, 96.1800],
        ], 4);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/bus-stops/popular')
            ->assertOk()
            ->json('data');

        $this->assertSame('ဆူးလေ', $data[0]['term']);
        $this->assertSame('ဆူးလေ(ပန်းခြံ)', $data[0]['name']);
        $this->assertSame(4, $data[0]['route_count']);
        $this->assertSame(4, $data[0]['terminal_count']);
        $this->assertSame(3, $data[0]['variant_count']);
        $this->assertSame(['10', '20', '30', '50'], $data[0]['lines']);
        $this->assertSame('အင်းစိန်', $data[1]['term']);
        $this->assertSame(3, $data[1]['route_count']);
        $this->assertSame(3, $data[1]['terminal_count']);
        $this->assertSame('တာမွေ', $data[2]['term']);
        $this->assertSame(2, $data[2]['terminal_count']);

        $this->assertSame('ကျောင်းရှေ့', $data[4]['term']);
        $this->assertSame(5, $data[4]['route_count']);
        $this->assertSame(0, $data[4]['terminal_count']);

        $this->getJson('/api/v1/bus-stops/popular?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.term', 'ဆူးလေ');

        $this->getJson('/api/v1/bus-stops/popular?limit=0')->assertUnprocessable();
        $this->getJson('/api/v1/bus-stops/popular?limit=21')->assertUnprocessable();
    }

    public function test_stop_detail_lists_every_line_and_direction(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['ပန်းဆိုးတန်း', 'Pansodan', 'Kyauktada', 16.7760, 96.1600],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ], 0, ['fare' => 500, 'service_start' => '05:00', 'service_end' => '21:00']);
        $this->busRoute('20', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['တာမွေ', 'Tamwe', 'Tamwe', 16.8060, 96.1660],
        ], 1);

        Sanctum::actingAs(User::factory()->create());

        $this->stopDetail('ဆူးလေ')
            ->assertOk()
            ->assertJsonPath('data.name', 'ဆူးလေ')
            ->assertJsonPath('data.name_en', 'Sule')
            ->assertJsonPath('data.lines', ['10', '20'])
            ->assertJsonPath('data.route_count', 2)
            ->assertJsonPath('data.direction_count', 4)
            ->assertJsonCount(4, 'data.routes')
            ->assertJsonPath('data.routes.0.line_number', '10')
            ->assertJsonPath('data.routes.0.towards', 'အင်းစိန်')
            ->assertJsonPath('data.routes.0.stop_index', 1)
            ->assertJsonPath('data.routes.0.stop_count', 3)
            ->assertJsonPath('data.routes.0.reversed', false)
            ->assertJsonPath('data.routes.1.line_number', '10')
            ->assertJsonPath('data.routes.1.towards', 'ဆူးလေ')
            ->assertJsonPath('data.routes.1.reversed', true);

        $this->stopDetail('sule')
            ->assertOk()
            ->assertJsonPath('data.name', 'ဆူးလေ');

        $this->stopDetail('Nowhere Land')
            ->assertNotFound()
            ->assertJsonPath('error.message', 'We could not match “Nowhere Land” to a YBS stop.');
    }

    public function test_stop_detail_resolves_names_containing_a_slash(): void
    {
        $this->busRoute('10', [
            ['၇/၈လမ်းဆုံ', 'Junction 7/8', 'Hlaing', 16.8100, 96.1300],
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->stopDetail('၇/၈လမ်းဆုံ')
            ->assertOk()
            ->assertJsonPath('data.name', '၇/၈လမ်းဆုံ')
            ->assertJsonPath('data.direction_count', 2);
    }

    public function test_stop_detail_requires_a_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-stops/detail')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['name']]]);
    }

    public function test_stop_detail_is_not_capped_to_the_summary_line_limit(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->busRoute((string) (10 + $i), [
                ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
                ["မှတ်တိုင် {$i}", "Stop {$i}", 'Tamwe', 16.80 + $i / 100, 96.16],
            ], $i);
        }

        Sanctum::actingAs(User::factory()->create());

        $this->stopDetail('ဆူးလေ')
            ->assertOk()
            ->assertJsonCount(7, 'data.lines')
            ->assertJsonPath('data.route_count', 7)
            ->assertJsonPath('data.direction_count', 14);
    }

    public function test_plan_returns_matches_when_a_stop_is_unknown(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('Sule', 'Nowhere Land');

        $this->assertNull($data['to']);
        $this->assertSame([], $data['options']);
        $this->assertSame([], $data['to_matches']);
        $this->assertNotEmpty($data['from_matches']);
    }

    public function test_plan_uses_english_and_township_aliases(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ(ပန်းခြံ)', 'Sule Garden', 'Kyauktada', 16.7745, 96.1583],
            ['အင်းစိန်ပန်းခြံ', 'Insein Garden', 'Insein', 16.8880, 96.1000],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->plan('Kyauktada', 'insein');

        $this->assertSame('ဆူးလေ(ပန်းခြံ)', $data['from']['name']);
        $this->assertSame('အင်းစိန်ပန်းခြံ', $data['to']['name']);
        $this->assertNotEmpty($data['options']);
    }

    public function test_plan_from_a_point_walks_to_the_stop_heading_towards_the_destination(): void
    {
        $this->busRoute('10', [
            ['ဆူးလေ', 'Sule', 'Kyauktada', 16.7745, 96.1583],
            ['ပန်းဆိုးတန်း', 'Pansodan', 'Kyauktada', 16.7760, 96.1600],
            ['အင်းစိန်', 'Insein', 'Insein', 16.8880, 96.1000],
        ], 0, ['fare' => 500]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/bus-routes/plan?to='.urlencode('အင်းစိန်')
            .'&from=Home&lat=16.7745&lng=96.1570&radius=0.2')
            ->assertOk()
            ->json('data');

        $this->assertNull($data['from']);
        $this->assertSame('Home', $data['origin']['label']);
        $this->assertSame(16.7745, $data['origin']['lat']);
        $this->assertSame('အင်းစိန်', $data['to']['name']);
        $this->assertNotEmpty($data['options']);

        $this->assertNotEmpty($data['boarding_stops']);
        $this->assertSame('ဆူးလေ', $data['boarding_stops'][0]['name']);
        $this->assertTrue($data['boarding_stops'][0]['nearest']);
        $this->assertTrue($data['boarding_stops'][0]['can_reach']);

        $option = $data['options'][0];
        $this->assertSame('ဆူးလေ', $option['walk']['stop']);
        $this->assertGreaterThan(0, $option['walk']['distance_km']);
        $this->assertGreaterThanOrEqual(1, $option['walk']['minutes']);
        $this->assertSame([16.7745, 96.157], $option['walk']['path'][0]);
        $this->assertSame('ဆူးလေ', $option['board_stop']);
        $this->assertSame($option['duration_min'] + $option['walk_minutes'], $option['total_duration_min']);
        $this->assertTrue($option['recommended']);

        $leg = $option['legs'][0];
        $this->assertSame('အင်းစိန်', $leg['towards']);
        $this->assertSame(1, $leg['board']['position']);
        $this->assertSame(3, $leg['route_stop_count']);
        $this->assertFalse($leg['reversed']);
    }

    public function test_plan_from_a_point_skips_the_nearest_stop_when_its_lines_head_the_other_way(): void
    {
        $this->busRoute('20', [
            ['နီးသောမှတ်တိုင်', 'Near Stop', 'Town', 16.7000, 96.1000],
            ['တစ်ဘက်မှတ်တိုင်', 'Other End', 'Town', 16.7200, 96.1200],
        ]);

        $this->busRoute('30', [
            ['လမ်းကြောင်းမှတ်တိုင်', 'Far Stop', 'Town', 16.7100, 96.1000],
            ['ပန်းတိုင်', 'Destination', 'Town', 16.7300, 96.1300],
        ], 1);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/bus-routes/plan?to='.urlencode('ပန်းတိုင်')
            .'&lat=16.7005&lng=96.1005&radius=2')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($data['boarding_stops']);

        $nearest = collect($data['boarding_stops'])->firstWhere('nearest', true);
        $this->assertNotNull($nearest);
        $this->assertSame('နီးသောမှတ်တိုင်', $nearest['name']);
        $this->assertFalse($nearest['can_reach']);

        $reachable = collect($data['boarding_stops'])->firstWhere('can_reach', true);
        $this->assertNotNull($reachable);
        $this->assertSame('လမ်းကြောင်းမှတ်တိုင်', $reachable['name']);
        $this->assertTrue($reachable['recommended']);
        $this->assertSame('လမ်းကြောင်းမှတ်တိုင်', $data['boarding_stops'][0]['name']);

        $this->assertNotEmpty($data['options']);
        $this->assertSame('လမ်းကြောင်းမှတ်တိုင်', $data['options'][0]['walk']['stop']);
        $this->assertSame('ပန်းတိုင်', $data['options'][0]['legs'][0]['alight']['name']);
        $this->assertSame('ပန်းတိုင်', $data['options'][0]['legs'][0]['towards']);
    }

    public function test_plan_from_a_point_uses_the_return_direction_when_that_heads_to_the_destination(): void
    {
        $this->busRoute('10', [
            ['မှတ်တိုင် A', 'Stop A', 'Town', 16.7000, 96.1000],
            ['မှတ်တိုင် B', 'Stop B', 'Town', 16.7100, 96.1100],
            ['မှတ်တိုင် C', 'Stop C', 'Town', 16.7200, 96.1200],
        ]);

        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/bus-routes/plan?to='.urlencode('မှတ်တိုင် A')
            .'&lat=16.7100&lng=96.1100&radius=1')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($data['options']);

        $leg = $data['options'][0]['legs'][0];
        $this->assertTrue($leg['reversed']);
        $this->assertSame('မှတ်တိုင် B', $leg['board']['name']);
        $this->assertSame('မှတ်တိုင် A', $leg['alight']['name']);
        $this->assertSame('မှတ်တိုင် A', $leg['towards']);
    }

    public function test_plan_from_a_point_validates_the_coordinates(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/plan?to=Sule&lat=16.7')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['lng']]]);

        $this->getJson('/api/v1/bus-routes/plan?to=Sule&lng=96.1')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['lat']]]);

        $this->getJson('/api/v1/bus-routes/plan?to=Sule&lat=91&lng=96.1')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-routes/plan?to=Sule&lat=16.7&lng=96.1&radius=0')
            ->assertUnprocessable();
    }

    public function test_plan_validates_its_parameters(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/bus-routes/plan')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['from', 'to']]]);

        $this->getJson('/api/v1/bus-routes/plan?from=Sule&to=Sule')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['to']]]);

        $this->getJson('/api/v1/bus-routes/plan?from='.str_repeat('a', 81).'&to=Sule')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bus-routes/plan?from=Sule&to=Insein&time=25:00')
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['time']]]);
    }

    public function test_journey_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/bus-stops?q=sule')->assertUnauthorized();
        $this->getJson('/api/v1/bus-stops/popular')->assertUnauthorized();
        $this->getJson('/api/v1/bus-stops/nearby?lat=16.7&lng=96.1')->assertUnauthorized();
        $this->getJson('/api/v1/bus-stops/detail?name='.urlencode('ဆူးလေ'))->assertUnauthorized();
        $this->getJson('/api/v1/bus-routes/plan?from=A&to=B')->assertUnauthorized();
    }
}
