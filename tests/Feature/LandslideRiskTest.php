<?php

namespace Tests\Feature;

use App\Modules\Weather\Services\LandslideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Landslide exposure is derived, not fed: steep ground plus incoming rain.
 */
class LandslideRiskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Only the elevation grid is mocked per test; anything else that tries
        // to leave the process is an error the services degrade around.
        Http::preventStrayRequests();
    }

    public function test_it_stays_quiet_when_the_operator_switches_the_feed_off(): void
    {
        config(['weather.hazards.landslide.enabled' => false]);

        $result = app(LandslideService::class)->assess(21.0, 97.0, $this->rain(120));

        $this->assertSame('disabled', $result['status']);
        $this->assertSame([], $result['alerts']);
    }

    public function test_the_feed_is_on_by_default(): void
    {
        $this->assertTrue((bool) config('weather.hazards.landslide.enabled'));
    }

    public function test_steep_ground_under_heavy_rain_raises_a_danger_alert(): void
    {
        config(['weather.hazards.landslide' => ['enabled' => true, 'sample_km' => 2.5]]);

        Http::fake([
            'api.open-meteo.com/v1/elevation*' => Http::response(['elevation' => [180, 900, 60, 720, 540]]),
        ]);

        $result = app(LandslideService::class)->assess(21.01, 97.01, $this->rain(150));

        $this->assertSame('ok', $result['status']);
        $this->assertSame('danger', $result['landslide']['level']);
        $this->assertGreaterThanOrEqual(70, $result['landslide']['risk']);
        $this->assertSame(840.0, $result['landslide']['relief_m']);

        $alert = $result['alerts'][0];
        $this->assertSame('landslide-danger', $alert['key']);
        $this->assertSame('landslide', $alert['hazard']);
        $this->assertSame('danger', $alert['severity']);
        $this->assertSame('မြေပြစ်ကျဆင်းမှု အန္တရာယ်', $alert['title_myanmar']);
        $this->assertNotEmpty($alert['advice']);
    }

    public function test_a_soaking_on_a_steep_slope_outranks_drizzle_on_a_hill(): void
    {
        config(['weather.hazards.landslide' => ['enabled' => true, 'sample_km' => 2.5]]);

        Http::fake([
            'api.open-meteo.com/v1/elevation*' => Http::response(['elevation' => [250, 1050, 200, 900, 700]]),
        ]);

        $service = app(LandslideService::class);

        $this->assertSame('watch', $service->assess(21.02, 97.02, $this->rain(12))['landslide']['level']);
        $this->assertSame('warning', $service->assess(21.02, 97.02, $this->rain(70))['landslide']['level']);
    }

    public function test_flat_ground_stays_silent_however_hard_it_rains(): void
    {
        config(['weather.hazards.landslide' => ['enabled' => true, 'sample_km' => 2.5]]);

        Http::fake([
            'api.open-meteo.com/v1/elevation*' => Http::response(['elevation' => [12, 14, 11, 13, 12]]),
        ]);

        $result = app(LandslideService::class)->assess(16.8661, 96.1951, $this->rain(200));

        $this->assertSame('ok', $result['status']);
        $this->assertSame('low', $result['landslide']['level']);
        $this->assertSame(0, $result['landslide']['risk']);
        $this->assertSame([], $result['alerts']);
    }

    public function test_a_dead_elevation_grid_degrades_the_feed_instead_of_blanking_the_report(): void
    {
        config(['weather.hazards.landslide' => ['enabled' => true, 'sample_km' => 2.5]]);

        $result = app(LandslideService::class)->assess(21.03, 97.03, $this->rain(150));

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['landslide']);
        $this->assertSame([], $result['alerts']);

        $report = $this->getJson('/api/weather?latitude=21.03&longitude=97.03')->assertOk();

        $this->assertSame('unavailable', collect($report->json('feeds'))->firstWhere('key', 'terrain-landslide')['status']);
        $this->assertSame([], $report->json('landslide'));
    }

    public function test_the_report_carries_landslide_exposure_next_to_the_rain_alerts(): void
    {
        config(['weather.hazards.landslide' => ['enabled' => true, 'sample_km' => 2.5]]);

        Http::fake([
            'api.open-meteo.com/v1/elevation*' => Http::response(['elevation' => [400, 950, 300, 800, 600]]),
            'api.open-meteo.com/v1/forecast*' => Http::response($this->forecast()),
        ]);

        $report = $this->getJson('/api/weather?latitude=21.04&longitude=97.04')->assertOk();

        $this->assertSame('ok', collect($report->json('feeds'))->firstWhere('key', 'terrain-landslide')['status']);
        $this->assertGreaterThan(0, $report->json('landslide.risk'));
        $this->assertContains('landslide', array_column($report->json('alerts'), 'hazard'));
        $this->assertContains('landslide', array_column($report->json('coverage'), 'key'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rain(float $totalMm): array
    {
        $hours = [];
        $perHour = $totalMm / 24;

        for ($i = 0; $i < 72; $i++) {
            $hours[] = [
                'time' => now()->addHours($i)->toIso8601String(),
                'precipitation' => $i < 24 ? round($perHour, 2) : 0.0,
                'precipitation_probability' => $i < 24 ? 90 : 20,
            ];
        }

        return $hours;
    }

    /**
     * @return array<string, mixed>
     */
    private function forecast(): array
    {
        $hours = array_map(
            static fn (int $i) => now()->addHours($i)->toIso8601String(),
            range(0, 47),
        );

        return [
            'current' => [
                'temperature_2m' => 30,
                'precipitation' => 4,
                'precipitation_probability' => 90,
                'wind_speed_10m' => 40,
                'weather_code' => 63,
                'time' => $hours[0],
            ],
            'hourly' => [
                'time' => $hours,
                'temperature_2m' => array_fill(0, 48, 28),
                'precipitation_probability' => array_fill(0, 48, 90),
                'precipitation' => array_fill(0, 48, 6),
                'weather_code' => array_fill(0, 48, 63),
            ],
            'daily' => [
                'time' => [now()->toDateString(), now()->addDay()->toDateString()],
                'weather_code' => [63, 63],
                'temperature_2m_max' => [31, 30],
                'temperature_2m_min' => [24, 24],
                'precipitation_sum' => [90, 70],
                'precipitation_probability_max' => [90, 80],
                'wind_speed_10m_max' => [45, 40],
                'sunrise' => ['06:00', '06:00'],
                'sunset' => ['18:00', '18:00'],
            ],
        ];
    }
}
