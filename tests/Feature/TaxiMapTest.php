<?php

namespace Tests\Feature;

use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiMapTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = ['lat' => 16.7746, 'lng' => 96.1594];

    private const DROPOFF = ['lat' => 16.9073, 'lng' => 96.1332];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // Router failover is opt-in per test so the suite never reaches the
        // network when the primary fake is down.
        config()->set('atutu.taxi.map.routing.fallback_urls', []);
        $this->seed(TaxiSeeder::class);
    }

    private function rider(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_meta_exposes_map_tiles_and_defaults(): void
    {
        $this->rider();

        $map = $this->getJson('/api/taxi/meta')
            ->assertOk()
            ->json('map');

        $this->assertIsArray($map);
        $this->assertStringContainsString('{z}', $map['tile_url']);
        $this->assertTrue($map['routing_enabled']);
        $this->assertTrue($map['geocoding_enabled']);
        $this->assertGreaterThan(0, $map['default_zoom']);
    }

    public function test_every_map_surface_draws_openstreetmap_tiles(): void
    {
        $this->rider();

        // OpenStreetMap is the source everywhere: the server hands out its tile
        // host, and the web client keeps the CDN mirror of the same OSM data
        // only as the failover for when the volunteer server throttles us.
        $this->assertSame(
            'tile.openstreetmap.org',
            parse_url((string) config('atutu.taxi.map.tile_url'), PHP_URL_HOST),
        );
        $this->assertStringContainsString('OpenStreetMap', (string) config('atutu.taxi.map.tile_attribution'));

        $shared = (string) file_get_contents(public_path('web/map-basemap.js'));

        $this->assertMatchesRegularExpression('/const MAP_BASEMAPS = \[\s*\{[^}]*tile\.openstreetmap\.org/s', $shared);
        $this->assertStringContainsString(
            'basemaps.cartocdn.com',
            $shared,
            'The mirror of the same OSM data must stay as a failover source.',
        );

        $js = (string) file_get_contents(public_path('web/app.js'));

        $this->assertSame(
            0,
            substr_count($js, 'const MAP_BASEMAPS'),
            'The tile list lives in map-basemap.js, not in the shell bundle.',
        );
        $this->assertGreaterThanOrEqual(
            7,
            substr_count($js, 'addMapBasemap('),
            'Each Leaflet surface must register its basemap through the shared helper.',
        );

        // The admin and agent Blade maps use the same helper instead of pinning
        // a tile host, so a throttled source degrades in one place for all of them.
        foreach ([
            'resources/views/admin/taxi/live.blade.php',
            'resources/views/admin/locations/map.blade.php',
            'resources/views/admin/territory/boundaries.blade.php',
            'resources/views/territory/fence.blade.php',
            'resources/views/admin/miniapps/business.blade.php',
        ] as $view) {
            $blade = (string) file_get_contents(base_path($view));

            $this->assertStringContainsString('web/map-basemap.js', $blade, "{$view} never loads the shared basemap helper.");
            $this->assertStringContainsString('AtutuMapBasemap.addBasemap(', $blade, "{$view} must source tiles through the shared helper.");
            $this->assertStringNotContainsString('L.tileLayer(', $blade, "{$view} must not pin a tile host.");
        }

        $this->assertSame(
            'tile.openstreetmap.org',
            parse_url((string) config('flight_radar.map.layers')[0]['url'], PHP_URL_HOST),
        );
    }

    public function test_map_links_point_at_openstreetmap_not_google(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        $this->assertStringNotContainsString(
            'google.com/maps',
            $js,
            'Embedded maps are OpenStreetMap, so links out must name the same place.',
        );
        $this->assertMatchesRegularExpression('/function osmLink\(\{ latitude, longitude/', $js);
        $this->assertStringContainsString('https://www.openstreetmap.org/directions?to=', $js);
        $this->assertStringContainsString('https://www.openstreetmap.org/?mlat=', $js);

        $blade = (string) file_get_contents(resource_path('views/admin/miniapps/business.blade.php'));

        $this->assertStringNotContainsString('google.com/maps', $blade);
        $this->assertStringContainsString('openstreetmap.org/?mlat=', $blade);
    }

    public function test_the_basemap_helper_notices_a_host_that_answers_200_with_a_block_tile(): void
    {
        // tile.openstreetmap.org does not return an error when it throttles an
        // IP: it answers 200 + image/png with its "Access blocked" artwork, so
        // Leaflet's tileerror never fires and a failover that counts errors
        // paints that picture across every map in the product.
        $helper = (string) file_get_contents(public_path('web/map-basemap.js'));

        $this->assertStringContainsString('x-blocked', $helper);
        $this->assertStringContainsString('sameBytes', $helper, 'Only equal bytes can prove a placeholder.');
        $this->assertMatchesRegularExpression('/PROBE_CELLS = \[\s*\[\d+, \d+, \d+\],\s*\[\d+, \d+, \d+\],/s', $helper);
        $this->assertStringContainsString('atutu-map-notice', $helper, 'A dead tile host must say so instead of looking blank.');

        // The x-blocked header is not CORS-exposed, so a page cannot read it and
        // a host that slips one real tile between placeholders survives a byte
        // check alone. Placeholder artwork is a flat graphic; a map tile is not.
        $this->assertStringContainsString('createImageBitmap', $helper);
        preg_match('/LIVE_TILE_COLORS = (\d+)/', $helper, $colours);
        $this->assertNotEmpty($colours, 'The helper has no colour threshold to separate a graphic from a tile.');
        $this->assertLessThan(100, (int) $colours[1], 'The threshold has to sit between a flat graphic and a real tile.');

        // A throttled host refuses `fetch` with a CORS-less error while the same
        // tile still paints as an <img> — measured: opentopomap probed false twice
        // in the seconds after all 15 of its tiles had loaded. A fetch-only probe
        // therefore calls a working source dead, and the chain falls through to
        // the blocked built-ins. A refusal has to be re-checked by painting.
        $this->assertMatchesRegularExpression(
            '/catch\s*\{\s*return null;/s',
            $helper,
            'A refused fetch must be reported as unknown, not as a dead host.',
        );
        $this->assertMatchesRegularExpression(
            '/return verdict === null \? probeViaImage\(source\) : verdict;/',
            $helper,
            'Only an unknown fetch verdict may fall through to the image probe.',
        );
        $this->assertStringContainsString(
            "image.crossOrigin = 'anonymous'",
            $helper,
            'The image fallback must keep the pixels readable so the placeholder test still applies.',
        );

        preg_match('/async function probeViaImage.*?^    \}/ms', $helper, $imageProbe);
        $this->assertStringContainsString('sameBytes', $imageProbe[0] ?? '', 'The image fallback must keep the two-cell placeholder test.');
        $this->assertStringContainsString('LIVE_TILE_COLORS', $imageProbe[0] ?? '', 'The image fallback must keep the colour threshold.');
        // An unreadable painted tile cannot be checked for placeholder artwork, so
        // the byte path gets one more chance before that verdict is trusted.
        $this->assertStringContainsString('probeViaFetch(source)', $imageProbe[0] ?? '', 'The image fallback must re-ask the byte path before trusting a tile it cannot read.');
        preg_match('/IMAGE_BUDGET = (\d+)/', $helper, $budget);
        $this->assertNotEmpty($budget, 'The image fallback has no stall limit.');
        $this->assertLessThanOrEqual(12000, (int) $budget[1], 'One shared budget, or a dead host holds every map open for two timeouts.');
        $this->assertGreaterThanOrEqual(2, substr_count($imageProbe[0] ?? '', 'spare()'), 'Both image attempts have to run inside one shared deadline, not one timeout each.');

        // A blocked placeholder loads as an ordinary image, so a tileload handler
        // that trusts it would cache a dead host as healthy for the next map.
        $this->assertSame(0, substr_count($helper, 'verdicts[key(source)] = true'));

        // The shell and the worker must ship the same helper, or a device keeps
        // running the precached copy that cannot detect the block.
        $shell = (string) file_get_contents(public_path('web/index.html'));
        $worker = (string) file_get_contents(public_path('web/sw.js'));

        preg_match('/map-basemap\.js\?v=([\w-]+)/', $shell, $shellVersion);
        preg_match('/map-basemap\.js\?v=([\w-]+)/', $worker, $workerVersion);

        $this->assertNotEmpty($shellVersion[1] ?? '');
        $this->assertSame($shellVersion[1], $workerVersion[1] ?? null, 'The service worker precaches a different helper build than the page loads.');

        // The radar surface pins its own layer, so it has to route through the
        // shared helper too or it keeps painting the blocked source.
        $js = (string) file_get_contents(public_path('web/app.js'));

        $this->assertStringNotContainsString('tiles = window.L.tileLayer(layer.url', $js);
        $this->assertStringContainsString('tiles = addMapBasemap(map, host, {', $js);

        foreach (['public/web/styles.css', 'public/admin.css'] as $sheet) {
            $this->assertStringContainsString(
                '.atutu-map-notice',
                (string) file_get_contents(base_path($sheet)),
                "{$sheet} leaves the blocked-map notice unstyled.",
            );
        }
    }

    public function test_an_admin_can_move_every_map_onto_another_tile_host(): void
    {
        // A tile host is a licensing decision, not a code decision: whoever holds
        // the contract has to be able to switch the whole product onto it without
        // a deploy, and every surface must follow in the same request cycle.
        $admin = $this->mapAdmin();
        $this->actingAs($admin);

        $this->put(route('admin.settings.update', 'maps'), [
            'settings' => [
                'tile_url' => 'https://tiles.example.test/{z}/{x}/{y}.png',
                'tile_attribution' => '© Example Tiles',
                'tile_fallback_url' => 'https://mirror.example.test/{z}/{x}/{y}.png',
                'tile_fallback_attribution' => '© Example Mirror',
                'max_zoom' => '18',
            ],
        ])->assertSessionHasNoErrors();

        // The next request boots with the saved rows applied; a test stays in one
        // booted application, so the same hydration is asked for explicitly.
        app(SettingsConfigurator::class)->apply();

        $this->assertSame(
            'https://tiles.example.test/{z}/{x}/{y}.png',
            config('atutu.taxi.map.tile_url'),
            'The saved row never reached configuration, so the pages below would still ship the old host.',
        );

        $this->rider();

        $taxi = $this->getJson('/api/taxi/meta')->assertOk()->json('map');
        $this->assertSame('https://tiles.example.test/{z}/{x}/{y}.png', $taxi['tile_url']);
        $this->assertSame('© Example Tiles', $taxi['tile_attribution']);
        $this->assertSame('https://mirror.example.test/{z}/{x}/{y}.png', $taxi['tile_fallback_url']);
        $this->assertSame('© Example Mirror', $taxi['tile_fallback_attribution']);
        $this->assertSame(18, $taxi['max_zoom']);

        // The mobile app reads its basemap from here, so an override that only
        // reaches the web would leave phones drawing tiles nobody licensed.
        $client = $this->getJson('/api/app/config')->assertOk()->json('map');
        $this->assertSame('https://tiles.example.test/{z}/{x}/{y}.png', $client['tile_url']);
        $this->assertSame('https://mirror.example.test/{z}/{x}/{y}.png', $client['tile_fallback_url']);

        $radar = $this->getJson('/api/flight-radar/meta')->assertOk()->json('map.layers.0');
        $this->assertSame('https://tiles.example.test/{z}/{x}/{y}.png', $radar['url']);
        $this->assertSame('© Example Tiles', $radar['attribution']);

        // A template that cannot address a tile is refused at the form, because
        // one typo would silently grey out six maps after the next probe fails.
        $this->actingAs($admin);

        foreach (['http://tiles.example.test/{z}/{x}/{y}.png', 'https://tiles.example.test/{z}/{x}.png', 'not a url'] as $rejected) {
            $this->put(route('admin.settings.update', 'maps'), [
                'settings' => ['tile_url' => $rejected, 'max_zoom' => '18'],
            ])->assertSessionHasErrors('settings.tile_url');
        }
    }

    public function test_no_shipped_fallback_list_carries_a_commercial_tile_host(): void
    {
        // Esri's hosted basemap answers from this network where OSM is throttled,
        // but its free tier is licensed for non-commercial use only, so it may be
        // configured by an operator and must never be what the product ships.
        $helper = (string) file_get_contents(public_path('web/map-basemap.js'));
        $flutter = (string) file_get_contents(base_path('Mobile/lib/shared/utils/map_tiles.dart'));

        foreach (['map-basemap.js' => $helper, 'map_tiles.dart' => $flutter] as $label => $source) {
            $this->assertStringNotContainsStringIgnoringCase('arcgis', $source, "{$label} ships a commercial host as a fallback.");
            $this->assertStringNotContainsStringIgnoringCase('esri', $source, "{$label} ships a commercial host as a fallback.");
        }

        $this->assertStringContainsString("'https://tile.openstreetmap.org/{z}/{x}/{y}.png'", $helper);
        $this->assertStringContainsString("url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'", $flutter);

        // The operator's pair has to reach the helper, or Admin > Maps is a field
        // that saves a value nothing reads.
        $this->assertStringContainsString('addBasemap, configure, probe', $helper);
        $this->assertStringContainsString('AtutuMapBasemap.configure(', (string) file_get_contents(public_path('web/app.js')));
        $this->assertStringContainsString('atutuApplyServerBasemap(', (string) file_get_contents(base_path('Mobile/lib/core/config/runtime_config_provider.dart')));

        foreach ([
            'resources/views/admin/locations/map.blade.php',
            'resources/views/admin/miniapps/business.blade.php',
            'resources/views/admin/taxi/live.blade.php',
            'resources/views/admin/territory/boundaries.blade.php',
            'resources/views/territory/fence.blade.php',
        ] as $view) {
            $this->assertStringContainsString(
                'fallback',
                (string) file_get_contents(base_path($view)),
                "{$view} mounts a basemap with no fallback, so a blocked host leaves it with nothing to try.",
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mapAdmin(): User
    {
        return User::factory()->admin()->create([
            'name' => 'Maps Admin',
            'email' => 'maps-admin@atutu.test',
            'password' => 'correct-horse',
        ]);
    }

    public function test_map_surfaces_load_leaflet_from_the_vendored_copy(): void
    {
        // A device on a LAN-only network, or any request while a CDN is down, must
        // still get a map: every surface loads the copy under public/web/vendor,
        // which is also the one public/web/sw.js precaches.
        $views = [
            'resources/views/admin/taxi/live.blade.php',
            'resources/views/admin/locations/map.blade.php',
            'resources/views/admin/territory/boundaries.blade.php',
            'resources/views/territory/fence.blade.php',
            'resources/views/admin/miniapps/business.blade.php',
        ];

        foreach ($views as $view) {
            $blade = (string) file_get_contents(base_path($view));

            $this->assertStringContainsString("asset('web/vendor/leaflet/leaflet.js')", $blade, "{$view} does not load the vendored Leaflet script.");
            $this->assertStringContainsString("asset('web/vendor/leaflet/leaflet.css')", $blade, "{$view} does not load the vendored Leaflet stylesheet.");
            $this->assertStringNotContainsString('unpkg.com', $blade, "{$view} still pulls Leaflet from a CDN.");
        }
    }

    public function test_vendored_leaflet_marker_images_are_present(): void
    {
        // L.marker() without an explicit icon resolves its PNGs relative to the
        // loaded leaflet.css, so a vendored stylesheet needs the images folder
        // beside it or the pin is invisible on a perfectly good map.
        $dir = public_path('web/vendor/leaflet/images');

        foreach (['marker-icon.png', 'marker-icon-2x.png', 'marker-shadow.png', 'layers.png', 'layers-2x.png'] as $file) {
            $path = $dir.'/'.$file;

            $this->assertFileExists($path);
            $this->assertGreaterThan(0, (int) filesize($path), "{$file} is empty.");
        }
    }

    public function test_neighbour_rings_are_not_flipped_twice(): void
    {
        // TerritoryBoundary::latLngRing() already returns [lat, lng]; the editor
        // stores the drawn ring as [lng, lat], so only the edited ring may flip.
        $blade = (string) file_get_contents(base_path('resources/views/admin/territory/boundaries.blade.php'));

        $this->assertStringNotContainsString('toLatLng(ring.ring)', $blade);
        $this->assertStringContainsString('asLatLng(ring.ring)', $blade);
    }

    public function test_place_search_returns_saved_and_landmark_matches(): void
    {
        $this->rider();
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);

        $data = $this->getJson('/api/taxi/places?q=Shwedagon&lat='.self::PICKUP['lat'].'&lng='.self::PICKUP['lng'])
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($data);
        $this->assertSame('Shwedagon Pagoda', $data[0]['label']);
        $this->assertArrayHasKey('distance_km', $data[0]);
    }

    public function test_place_search_requires_a_two_character_query(): void
    {
        $this->rider();

        $this->getJson('/api/taxi/places?q=S')
            ->assertStatus(422)
            ->assertJsonValidationErrors('q');
    }

    public function test_reverse_pin_resolves_the_nearest_landmark(): void
    {
        $this->rider();
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 200)]);

        $place = $this->getJson('/api/taxi/places/reverse?lat=16.7747&lng=96.1595')
            ->assertOk()
            ->json('place');

        $this->assertSame('Sule Pagoda', $place['label']);
        $this->assertEqualsWithDelta(16.7747, $place['latitude'], 0.0001);
    }

    public function test_route_uses_osrm_geometry_and_pricing_metrics(): void
    {
        $this->rider();

        Http::fake([
            'router.project-osrm.org/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 19020.4,
                    'duration' => 1235.4,
                    'geometry' => [
                        'coordinates' => [
                            [96.1594, 16.7746],
                            [96.1500, 16.8000],
                            [96.1332, 16.9073],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $route = $this->getJson('/api/taxi/route?'.http_build_query([
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
        ]))
            ->assertOk()
            ->json('route');

        $this->assertSame('osrm', $route['source']);
        $this->assertCount(3, $route['geometry']);
        $this->assertEqualsWithDelta(16.7746, $route['geometry'][0][0], 0.0001);
        $this->assertEqualsWithDelta(96.1594, $route['geometry'][0][1], 0.0001);
        $this->assertGreaterThan(0, $route['distance_km']);
        $this->assertGreaterThan(0, $route['duration_minutes']);
        $this->assertEqualsWithDelta(19.02, $route['provider']['distance_km'], 0.01);
    }

    public function test_route_keeps_the_quickest_alternative_and_snaps_pins_to_roads(): void
    {
        $this->rider();

        Http::fake([
            'router.project-osrm.org/*' => Http::response([
                'code' => 'Ok',
                'routes' => [
                    [
                        'distance' => 19500.0,
                        'duration' => 1400.0,
                        'geometry' => [
                            'coordinates' => [
                                [96.1594, 16.7746],
                                [96.1500, 16.8000],
                                [96.1332, 16.9073],
                            ],
                        ],
                    ],
                    [
                        'distance' => 18250.0,
                        'duration' => 1180.0,
                        'geometry' => [
                            'coordinates' => [
                                [96.1601, 16.7751],
                                [96.1450, 16.8000],
                                [96.1336, 16.9070],
                            ],
                        ],
                    ],
                ],
                'waypoints' => [
                    ['name' => 'Sule Pagoda Road', 'distance' => 6.2, 'location' => [96.1601, 16.7751]],
                    ['name' => 'Pyay Road', 'distance' => 18.4, 'location' => [96.1336, 16.9070]],
                ],
            ], 200),
        ]);

        $route = $this->getJson('/api/taxi/route?'.http_build_query([
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
        ]))
            ->assertOk()
            ->json('route');

        $this->assertSame('osrm', $route['source']);
        $this->assertTrue($route['pickup']['snapped']);
        $this->assertEqualsWithDelta(16.7751, $route['pickup']['latitude'], 0.0001);
        $this->assertEqualsWithDelta(96.1601, $route['pickup']['longitude'], 0.0001);
        $this->assertSame('Sule Pagoda Road', $route['pickup']['road']);
        $this->assertEqualsWithDelta(6.2, $route['pickup']['offset_m'], 0.1);
        $this->assertTrue($route['dropoff']['snapped']);
        $this->assertSame('Pyay Road', $route['dropoff']['road']);
        // The quicker alternative (1180s) must be the one drawn.
        $this->assertEqualsWithDelta(16.7751, $route['geometry'][0][0], 0.0001);
        $this->assertEqualsWithDelta(18.25, $route['provider']['distance_km'], 0.01);
    }

    public function test_route_uses_the_fallback_router_when_the_primary_is_down(): void
    {
        $this->rider();
        config()->set('atutu.taxi.map.routing.fallback_urls', ['https://routing.openstreetmap.de/routed-car']);

        Http::fake([
            'router.project-osrm.org/*' => Http::response(['code' => 'Vendor'], 503),
            'routing.openstreetmap.de/*' => Http::response([
                'code' => 'Ok',
                'routes' => [[
                    'distance' => 19110.0,
                    'duration' => 1210.0,
                    'geometry' => [
                        'coordinates' => [
                            [96.1594, 16.7746],
                            [96.1480, 16.8010],
                            [96.1332, 16.9073],
                        ],
                    ],
                ]],
            ], 200),
        ]);

        $route = $this->getJson('/api/taxi/route?'.http_build_query([
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
        ]))
            ->assertOk()
            ->json('route');

        $this->assertSame('osrm', $route['source']);
        $this->assertCount(3, $route['geometry']);
        $this->assertEqualsWithDelta(19.11, $route['provider']['distance_km'], 0.01);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'routing.openstreetmap.de'));
    }

    public function test_route_adds_rush_hour_traffic_to_the_eta(): void
    {
        $this->rider();
        Carbon::setTestNow(Carbon::parse('2026-11-10 08:15:00', 'Asia/Yangon'));
        Http::fake(['router.project-osrm.org/*' => Http::response(['code' => 'Vendor'], 503)]);

        try {
            $route = $this->getJson('/api/taxi/route?'.http_build_query([
                'pickup_lat' => self::PICKUP['lat'],
                'pickup_lng' => self::PICKUP['lng'],
                'dropoff_lat' => self::DROPOFF['lat'],
                'dropoff_lng' => self::DROPOFF['lng'],
            ]))
                ->assertOk()
                ->json('route');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('fallback', $route['source']);
        $this->assertSame('heavy', $route['traffic']['level']);
        $this->assertSame('Morning rush', $route['traffic']['window']);
        $this->assertGreaterThan($route['base_duration_minutes'], $route['duration_minutes']);
        $this->assertGreaterThan(0, $route['traffic']['delay_minutes']);
        $this->assertFalse($route['pickup']['snapped']);
    }

    public function test_route_falls_back_to_a_smoothed_line_when_the_router_is_down(): void
    {
        $this->rider();
        Http::fake(['router.project-osrm.org/*' => Http::response(['code' => 'Vendor'], 503)]);

        $route = $this->getJson('/api/taxi/route?'.http_build_query([
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
        ]))
            ->assertOk()
            ->json('route');

        $this->assertSame('fallback', $route['source']);
        $this->assertNull($route['provider']);
        $this->assertGreaterThan(2, count($route['geometry']));
    }

    public function test_route_rejects_missing_coordinates(): void
    {
        $this->rider();

        $this->getJson('/api/taxi/route')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pickup_lat', 'dropoff_lat']);
    }

    public function test_route_accepts_intermediate_stops(): void
    {
        $this->rider();
        Http::fake(['router.project-osrm.org/*' => Http::response(['code' => 'Vendor'], 503)]);

        $route = $this->getJson('/api/taxi/route?'.http_build_query([
            'pickup_lat' => self::PICKUP['lat'],
            'pickup_lng' => self::PICKUP['lng'],
            'dropoff_lat' => self::DROPOFF['lat'],
            'dropoff_lng' => self::DROPOFF['lng'],
            'stops' => [[
                'latitude' => 16.8409,
                'longitude' => 96.1735,
            ]],
        ]))
            ->assertOk()
            ->json('route');

        $this->assertGreaterThan(0, $route['distance_km']);
        $this->assertGreaterThan(0, $route['duration_minutes']);
    }
}
