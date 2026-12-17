<?php

namespace Tests\Feature;

use App\Modules\FlightRadar\Services\OpenSkyService;
use App\Modules\MiniApps\Support\MiniAppPalette;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FlightRadarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_it_decodes_a_recorded_position_block(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $response = $this->getJson('/api/flight-radar?zone=yangon')->assertOk();

        $response->assertJsonPath('source', 'live')
            ->assertJsonPath('observed_at_unix', 1764057600)
            ->assertJsonPath('zone.key', 'yangon')
            ->assertJsonPath('summary.count', 3)
            ->assertJsonPath('summary.airborne', 2)
            ->assertJsonPath('summary.callsigns', 2);

        // The positional array is read by index, so every unit is checked here.
        $aircraft = collect($response->json('aircraft'))->keyBy('icao24');
        $first = $aircraft->get('781ed7');

        $this->assertSame('B72CW', $first['callsign']);
        $this->assertSame('China', $first['country']);
        $this->assertSame(4003, $first['altitude_ft']);
        $this->assertSame(500, $first['speed_kmh']);
        $this->assertSame(270, $first['speed_knots']);
        $this->assertSame(492, $first['climb_fpm']);
        $this->assertSame('7000', $first['squawk']);
        $this->assertSame('satellite', $first['source']);
        $this->assertFalse($first['on_ground']);
        $this->assertEqualsWithDelta(16.87, $first['latitude'], 0.001);

        $this->assertSame('VYYY', $first['nearest_field']['icao']);
        $this->assertSame('RGN', $first['nearest_field']['iata']);
        $this->assertLessThan(60, $first['nearest_field']['distance_km']);

        // A ground broadcast without a fix, and a truncated row, never reach a client.
        $this->assertNull($aircraft->get('000000'));
        $this->assertNull($aircraft->get('deadbe'));

        $grounded = $aircraft->get('894098');
        $this->assertTrue($grounded['on_ground']);
        $this->assertNull($grounded['callsign']);
        $this->assertNull($grounded['speed_kmh']);

        // Glyph colour and plain-language phase drive the map markers.
        $this->assertSame('airborne', $first['phase']);
        $this->assertSame('Climbing', $first['flight_phase']);
        $this->assertSame('Descending', $aircraft->get('502f3c')['flight_phase']);
        $this->assertSame('ground', $grounded['phase']);
        $this->assertSame('Taxiing', $grounded['flight_phase']);
    }

    public function test_it_asks_for_the_zone_bounding_box(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $this->getJson('/api/flight-radar?zone=mandalay')->assertOk();

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && str_contains($request->url(), 'opensky-network.org/api/states/all')
                && ! array_intersect_key($query, array_flip(['lat1', 'lon1', 'lat2', 'lon2']))
                && (float) ($query['lamin'] ?? 0) === 20.0
                && (float) ($query['lamax'] ?? 0) === 23.0
                && (float) ($query['lomin'] ?? 0) === 94.5
                && (float) ($query['lomax'] ?? 0) === 97.0;
        });
    }

    public function test_it_falls_back_to_a_labelled_sample_block(): void
    {
        Http::fake(['*' => Http::response(['error' => true], 500)]);

        $response = $this->getJson('/api/flight-radar?zone=yangon')->assertOk();

        $response->assertJsonPath('source', 'sample');

        $this->assertNotEmpty($response->json('notice'));
        $this->assertSame('Aircraft positions by OpenSky Network', $response->json('attribution.label'));
        $this->assertCount(7, $response->json('aircraft'));

        $bounds = $response->json('bounds');

        foreach ($response->json('aircraft') as $track) {
            $this->assertSame('sample', $track['source']);
            $this->assertGreaterThanOrEqual($bounds['south'], $track['latitude']);
            $this->assertLessThanOrEqual($bounds['north'], $track['latitude']);
            $this->assertGreaterThanOrEqual($bounds['west'], $track['longitude']);
            $this->assertLessThanOrEqual($bounds['east'], $track['longitude']);
        }
    }

    public function test_it_returns_503_when_the_fallback_is_disabled(): void
    {
        config(['flight_radar.sample.enabled' => false]);
        Http::fake(['*' => Http::response(['error' => true], 500)]);

        $this->getJson('/api/flight-radar?zone=yangon')->assertStatus(503);
    }

    public function test_it_degrades_when_the_upstream_host_cannot_be_reached(): void
    {
        // A DNS or connect failure arrives as a ConnectionException, not an HTTP status.
        Http::fake(function (): void {
            throw new ConnectionException("cURL error 6: Couldn't resolve host 'opensky-network.org'");
        });

        $this->getJson('/api/flight-radar?zone=yangon')
            ->assertOk()
            ->assertJsonPath('source', 'sample');

        config(['flight_radar.sample.enabled' => false]);

        $this->getJson('/api/flight-radar?zone=mandalay')->assertStatus(503);
    }

    public function test_it_validates_the_area_and_coordinate_pair(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $this->getJson('/api/flight-radar?zone=nowhere')->assertStatus(422);
        $this->getJson('/api/flight-radar?latitude=16.84')->assertStatus(422);
        $this->getJson('/api/flight-radar?latitude=16.84&longitude=96.17&radius_km=900')->assertStatus(422);

        $response = $this->getJson('/api/flight-radar?latitude=16.84&longitude=96.17')->assertOk();

        $bounds = $response->json('bounds');

        // A caller's own position must not silently fall back to the default zone.
        $this->assertNull($response->json('zone'));
        $this->assertLessThan(16.84, $bounds['south']);
        $this->assertGreaterThan(16.84, $bounds['north']);
        $this->assertLessThan(96.17, $bounds['west']);
        $this->assertGreaterThan(96.17, $bounds['east']);
        $this->assertLessThanOrEqual(25.0, ($bounds['north'] - $bounds['south']) * ($bounds['east'] - $bounds['west']));
    }

    public function test_it_stops_calling_upstream_once_the_allowance_is_spent(): void
    {
        config(['flight_radar.daily_call_budget' => 1]);
        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls += 1;

            return Http::response($this->recordedStates());
        });

        $this->getJson('/api/flight-radar?zone=yangon')->assertOk()->assertJsonPath('source', 'live');
        $this->assertSame(1, $calls);

        // The shared snapshot answers every client inside its window.
        $this->getJson('/api/flight-radar?zone=yangon')->assertOk()->assertJsonPath('source', 'live');
        $this->assertSame(1, $calls, 'A cached snapshot must not reach the provider again.');

        $this->travel(121)->seconds();

        $stale = $this->getJson('/api/flight-radar?zone=yangon')->assertOk();
        $stale->assertJsonPath('source', 'stale');

        $this->assertSame(1, $calls, 'An exhausted allowance must not reach the provider.');
        $this->assertStringContainsString('allowance', (string) $stale->json('notice'));
        $this->assertGreaterThanOrEqual(120, (int) $stale->json('age_seconds'));

        // A different area has no last-good snapshot, so the labelled sample is used.
        $this->getJson('/api/flight-radar?zone=mandalay')
            ->assertOk()
            ->assertJsonPath('source', 'sample');

        $this->assertSame(1, $calls);
    }

    public function test_meta_lists_areas_fields_and_the_remaining_allowance(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $response = $this->getJson('/api/flight-radar/meta')->assertOk();

        $response->assertJsonPath('default_zone', 'yangon')
            ->assertJsonPath('budget.budget', 360)
            ->assertJsonPath('budget.used', 0);

        $this->assertFalse($response->json('live'));

        // Every box stays under 25 square degrees, which is what keeps a poll at one credit.
        foreach ($response->json('zones') as $zone) {
            $area = abs($zone['bbox']['north'] - $zone['bbox']['south']) * abs($zone['bbox']['east'] - $zone['bbox']['west']);

            $this->assertLessThanOrEqual(25.0, $area, "Zone [{$zone['key']}] costs more than one credit.");
        }

        $this->assertCount(8, $response->json('zones'));

        foreach ($response->json('airports') as $airport) {
            $this->assertMatchesRegularExpression('/^VY[A-Z]{2}$/', $airport['icao']);
            $this->assertGreaterThan(9.0, (float) $airport['latitude'], "{$airport['icao']} latitude is off.");
            $this->assertLessThan(28.0, (float) $airport['latitude'], "{$airport['icao']} latitude is off.");
            $this->assertGreaterThan(92.0, (float) $airport['longitude'], "{$airport['icao']} longitude is off.");
            $this->assertLessThan(100.5, (float) $airport['longitude'], "{$airport['icao']} longitude is off.");
        }

        $this->assertCount(19, $response->json('airports'));
    }

    public function test_meta_hands_the_client_the_map_recipe(): void
    {
        $meta = $this->getJson('/api/flight-radar/meta')->assertOk()->json();
        $map = $meta['map'];
        $layers = collect($map['layers']);

        $this->assertSame(config('flight_radar.map.min_zoom'), $map['min_zoom']);
        $this->assertSame(config('flight_radar.map.default_zoom'), $map['zoom']);
        $this->assertSame(['street'], $layers->pluck('key')->all());
        $this->assertLessThan((int) $map['max_zoom'], (int) $map['min_zoom']);
        $this->assertSame(['latitude', 'longitude'], array_keys($map['center']));

        foreach ($layers as $layer) {
            foreach (['{z}', '{x}', '{y}'] as $token) {
                $this->assertStringContainsString($token, $layer['url'], "Layer [{$layer['key']}] is not a tile template.");
            }

            $this->assertNotEmpty($layer['attribution'], "Layer [{$layer['key']}] has no attribution.");
            $this->assertGreaterThanOrEqual((int) $map['max_zoom'], (int) $layer['max_zoom'], "Layer [{$layer['key']}] runs out of tiles before the map does.");

            // Tiles come from key-free public endpoints, so nothing secret leaves the server.
            $this->assertStringNotContainsString('key=', $layer['url']);
            $this->assertStringNotContainsString('key=', (string) ($layer['overlay']['url'] ?? ''));

            // Every layer is OpenStreetMap, so no imagery provider is embedded.
            $this->assertSame(
                'tile.openstreetmap.org',
                parse_url($layer['url'], PHP_URL_HOST),
                "Layer [{$layer['key']}] is not drawing OpenStreetMap tiles.",
            );
            $this->assertStringContainsString('OpenStreetMap', $layer['attribution']);
        }

        $this->assertNull($layers->first()['overlay'], 'Only the street layer is left, so no overlay is handed out.');

        foreach ($meta['glyph'] as $state => $colour) {
            $this->assertMatchesRegularExpression('/^#[0-9A-Fa-f]{6}$/', $colour, "Glyph colour [$state] is not a hex.");
        }

        // Radar apps paint a live airborne target in a signal colour, never in the app accent.
        $this->assertNotSame(
            mb_strtolower(MiniAppPalette::color('flight-radar')),
            mb_strtolower($meta['glyph']['airborne']),
        );

        $this->assertGreaterThanOrEqual(2, $meta['trail']['depth']);
        $this->assertGreaterThanOrEqual(15, $meta['refresh_seconds']);
    }

    public function test_it_holds_recent_positions_without_spending_another_credit(): void
    {
        Http::fake([
            'opensky-network.org/*' => Http::sequence()
                ->push($this->recordedStates())
                ->push($this->advancedStates()),
        ]);

        $first = $this->getJson('/api/flight-radar?zone=yangon')->assertOk();
        $trail = $first->json('trails')['781ed7'] ?? [];

        $this->assertCount(1, $trail, 'A first fix should start the track at one point.');
        $this->assertSame(4003, $trail[0][2]);
        $this->assertSame(1764057591, $trail[0][3]);

        $this->travel(121)->seconds();

        $second = $this->getJson('/api/flight-radar?zone=yangon')->assertOk();
        $trail = $second->json('trails')['781ed7'] ?? [];

        $this->assertCount(2, $trail, 'A moved report should extend the stored track.');
        $this->assertEqualsWithDelta(16.9123, $trail[1][0], 0.0001);
        $this->assertNotSame($trail[0][0], $trail[1][0]);
        $this->assertGreaterThan(4003, $trail[1][2]);

        // One lookup per poll window, whatever the trail work in between.
        Http::assertSentCount(2);
    }

    public function test_a_repeated_report_does_not_grow_the_track(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $points = $this->getJson('/api/flight-radar?zone=yangon')->assertOk()->json('trails')['781ed7'];

        $this->travel(121)->seconds();
        $this->getJson('/api/flight-radar?zone=yangon')->assertOk();
        $this->travel(121)->seconds();
        $again = $this->getJson('/api/flight-radar?zone=yangon')->assertOk()->json('trails')['781ed7'];

        $this->assertSame($points, $again, 'OpenSky re-issues the same fix between polls; the track must not repeat it.');
    }

    public function test_a_sample_block_carries_no_invented_history(): void
    {
        Http::fake(['*' => Http::response(['error' => true], 500)]);

        $this->getJson('/api/flight-radar?zone=yangon')
            ->assertOk()
            ->assertJsonPath('source', 'sample')
            ->assertJsonPath('trails', []);
    }

    public function test_an_emergency_squawk_outranks_everything_else(): void
    {
        Http::fake([
            'opensky-network.org/*' => Http::response([
                'time' => 1764057600,
                'states' => [
                    [
                        'abc123', 'MAYDAY  ', 'Myanmar', 1764057590, 1764057596,
                        96.1692, 16.8701, 300.0, false, 90.0, 220.0, 5.0,
                        null, 290.0, '7700', false, 'adsb',
                    ],
                    [
                        'def456', 'ROLLOUT ', 'Myanmar', 1764057590, 1764057596,
                        96.1692, 16.8701, null, true, 85.0, null, null,
                        null, null, '2200', false, 'adsb',
                    ],
                    [
                        '13579a', 'LONGRANGE', 'Myanmar', 1764057590, 1764057596,
                        95.1000, 21.5000, 9000.0, false, 230.0, 180.0, 0.0,
                        null, 8990.0, '2100', false, 'adsb',
                    ],
                ],
            ]),
        ]);

        $aircraft = collect($this->getJson('/api/flight-radar?zone=mandalay')
            ->assertOk()
            ->json('aircraft'))->keyBy('icao24');

        $this->assertSame('emergency', $aircraft->get('abc123')['phase']);
        $this->assertSame('Departure', $aircraft->get('abc123')['flight_phase']);

        $this->assertSame('ground', $aircraft->get('def456')['phase']);
        $this->assertSame('Take-off or landing roll', $aircraft->get('def456')['flight_phase']);

        $this->assertSame('airborne', $aircraft->get('13579a')['phase']);
        $this->assertSame('Cruise', $aircraft->get('13579a')['flight_phase']);
    }

    public function test_the_client_draws_the_radar_on_a_real_map(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        $this->assertSame(
            1,
            preg_match('/function buildFlightRadar\(view\)(.*?)(?=\n    function |\n    const )/s', $js, $match),
            'Could not locate buildFlightRadar in app.js.',
        );

        $screen = $match[1];

        foreach (['window.L.map(', 'window.L.tileLayer(', 'window.L.polyline(', 'window.L.circle('] as $call) {
            $this->assertStringContainsString($call, $screen, "The radar screen must draw with $call.");
        }

        $this->assertStringContainsString('window.L.divIcon(', $js, 'Aircraft markers must be rotated glyphs, not pins.');
        $this->assertStringContainsString('radarAircraftIcon(', $screen);
        $this->assertStringContainsString('/flight-radar/meta', $screen);
        $this->assertStringContainsString('radar-stage', $screen);
        $this->assertStringContainsString('map.remove()', $screen, 'The map must be torn down with mini.cleanup.');
        $this->assertStringNotContainsString('flightRadarPlot', $js, 'The hand-drawn SVG plot is gone.');

        $css = (string) file_get_contents(public_path('web/styles.css'));

        $this->assertStringContainsString('.radar-stage', $css);
        $this->assertStringNotContainsString('.radar-blip', $css, 'Obsolete SVG-plot styles should be gone.');
    }

    public function test_it_falls_back_when_the_provider_throttles_us(): void
    {
        Http::fake([
            'opensky-network.org/*' => Http::response([], 429, ['X-Rate-Limit-Retry-After-Seconds' => '90']),
        ]);

        $this->getJson('/api/flight-radar?zone=shan')->assertOk()->assertJsonPath('source', 'sample');
    }

    public function test_the_versioned_prefix_wraps_the_payload(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $this->getJson('/api/v1/flight-radar?zone=yangon')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.source', 'live');
    }

    public function test_it_404s_when_the_module_is_disabled(): void
    {
        config(['flight_radar.enabled' => false]);

        $this->getJson('/api/flight-radar')->assertStatus(404);
        $this->getJson('/api/flight-radar/meta')->assertStatus(404);
    }

    public function test_the_tile_summary_reads_cache_without_spending_a_lookup(): void
    {
        $this->fakeUpstream($this->recordedStates());

        $this->getJson('/api/flight-radar?zone=yangon')->assertOk();

        $summary = app(OpenSkyService::class)->cachedSummary(['zone' => 'yangon']);

        $this->assertNotNull($summary);
        $this->assertSame(3, $summary['count']);
        $this->assertSame(2, $summary['airborne']);
        $this->assertSame('live', $summary['source']);

        Http::assertSentCount(1);
    }

    /**
     * The same flights one poll later: a new fix, further along and higher,
     * which is what lets a trail grow without inventing positions.
     *
     * @return array<string, mixed>
     */
    private function advancedStates(): array
    {
        return [
            'time' => 1764057720,
            'states' => [
                [
                    '781ed7', 'B72CW   ', 'China', 1764057711, 1764057715,
                    96.1692, 16.9123, 4270.0, false, 138.9, 275.4, 2.5,
                    null, 1300.0, '7000', false, 'satellite',
                ],
                [
                    '502f3c', 'MM2041  ', 'Myanmar', 1764057709, 1764057716,
                    96.1900, 16.7400, 3260.0, false, 210.0, 95.2, -4.0,
                    null, 3240.0, '2257', false, 'satellite',
                ],
            ],
        ];
    }

    private function fakeUpstream(array $payload): void
    {
        Http::fake(['opensky-network.org/*' => Http::response($payload)]);
    }

    /**
     * A recorded OpenSky answer: positional arrays, one ground broadcast with no
     * fix, and one truncated row that must be dropped rather than guessed at.
     *
     * @return array<string, mixed>
     */
    private function recordedStates(): array
    {
        return [
            'time' => 1764057600,
            'states' => [
                [
                    '781ed7', 'B72CW   ', 'China', 1764057591, 1764057595,
                    96.1692, 16.8701, 1220.0, false, 138.9, 275.4, 2.5,
                    null, 1250.0, '7000', false, 'satellite',
                ],
                [
                    '894098', '       ', 'Bahrain', 1764057588, 1764057596,
                    96.1340, 16.9070, null, true, null, null, null,
                    null, null, null, false, 'ground',
                ],
                [
                    '502f3c', 'MM2041  ', 'Myanmar', 1764057589, 1764057596,
                    96.2210, 16.7740, 3400.0, false, 210.0, 95.2, -4.0,
                    null, 3380.0, '2257', false, 'satellite',
                ],
                [
                    '000000', 'NOWFIX  ', 'Myanmar', 1764057500, 1764057596,
                    null, null, null, true, 0.0, null, null,
                    null, null, null, false, 'unknown',
                ],
                ['deadbe', 'SHORT   ', 'Nowhere', 1764057500],
            ],
        ];
    }
}
