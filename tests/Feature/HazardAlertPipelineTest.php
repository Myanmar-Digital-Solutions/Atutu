<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The multi-hazard pipeline: several upstreams, one severity-sorted list, and
 * no feed is allowed to blank the screen.
 */
class HazardAlertPipelineTest extends TestCase
{
    use RefreshDatabase;

    private const MANDALAY = [21.9588, 96.0827];

    protected function setUp(): void
    {
        parent::setUp();

        // The forecast is left to fail on purpose so every assertion below is
        // about the hazard feeds, not the weather side.
        Http::preventStrayRequests();
    }

    public function test_a_nearby_major_quake_becomes_the_top_danger_alert(): void
    {
        $this->fakeQuakes([
            $this->quake(6.8, 15.0, '115 km WSW of Mandalay, Burma (Myanmar)', time() - 3600),
        ]);

        $report = $this->getReport();

        $quake = collect($report->json('alerts'))->firstWhere('hazard', 'earthquake');

        $this->assertNotNull($quake);
        $this->assertSame('danger', $quake['severity']);
        $this->assertSame('USGS', $quake['source']);
        $this->assertSame(6.8, $quake['magnitude']);
        $this->assertEquals(15.0, $quake['depth_km']);
        $this->assertEqualsWithDelta(115, $quake['distance_km'], 15);
        $this->assertStringNotContainsString('Burma (Myanmar)', $quake['place']);
        $this->assertDoesNotMatchRegularExpression('/^\d+ km /', $quake['place']);
        $this->assertSame($quake['key'], $report->json('alerts.0.key'), 'the danger quake should head the list');

        $event = $report->json('earthquakes.0');
        $this->assertSame(6.8, $event['magnitude']);
        $this->assertNotEmpty($event['ago']);
        $this->assertNotEmpty($event['occurred_at']);
    }

    public function test_a_subduction_quake_flagged_for_tsunami_raises_two_alerts(): void
    {
        $this->fakeQuakes([
            $this->quake(7.1, 18.0, 'offshore Rakhine', time() - 900, tsunami: true),
        ]);

        $report = $this->getReport();

        $hazards = array_column($report->json('alerts'), 'hazard');

        $this->assertContains('earthquake', $hazards);
        $this->assertContains('tsunami', $hazards);
        $this->assertSame('danger', collect($report->json('alerts'))->firstWhere('hazard', 'tsunami')['severity']);
    }

    public function test_unhealthy_air_rides_alongside_the_quake_alerts(): void
    {
        config(['weather.hazards.air_quality.unhealthy_aqi' => 151]);

        Http::fake([
            '*earthquake.usgs.gov*' => Http::response(['features' => []]),
            '*air-quality-api.open-meteo.com*' => Http::response([
                'current' => ['us_aqi' => 165, 'pm2_5' => 78.4, 'pm10' => 91.2, 'time' => now()->toIso8601String()],
            ]),
            '*flood-api.open-meteo.com*' => Http::response(['daily' => ['time' => [], 'river_discharge' => []]]),
        ]);

        $report = $this->getReport();

        $air = collect($report->json('alerts'))->firstWhere('hazard', 'air');

        $this->assertNotNull($air);
        $this->assertSame('warning', $air['severity']);
        $this->assertSame(165, $report->json('air_quality.us_aqi'));
        $this->assertNotEmpty($report->json('air_quality.band'));
        $this->assertSame('ok', collect($report->json('feeds'))->firstWhere('key', 'open-meteo-air')['status']);
    }

    public function test_river_flow_that_is_large_but_normal_does_not_alert(): void
    {
        $this->fakeRiver(baseline: 280, peak: 300);

        $report = $this->getReport();

        $this->assertNull(collect($report->json('alerts'))->firstWhere('key', 'river-surge'));
        $this->assertEqualsWithDelta(1.07, $report->json('river.ratio'), 0.05);
        $this->assertSame('ok', collect($report->json('feeds'))->firstWhere('key', 'open-meteo-flood')['status']);
    }

    public function test_a_discharge_spike_against_a_low_baseline_becomes_a_danger_flood(): void
    {
        $this->fakeRiver(baseline: 60, peak: 300);

        $report = $this->getReport();

        $flood = collect($report->json('alerts'))->firstWhere('key', 'river-surge');

        $this->assertNotNull($flood);
        $this->assertSame('danger', $flood['severity']);
        $this->assertSame('flood', $flood['hazard']);
        $this->assertEquals(300.0, $report->json('river.peak_cms'));
        $this->assertEquals(5.0, $report->json('river.ratio'));
        $this->assertSame('m³/s', $flood['unit']);
    }

    public function test_one_dead_feed_degrades_without_taking_the_others_down(): void
    {
        Http::fake([
            '*earthquake.usgs.gov*' => Http::response(['error' => 'gateway down'], 500),
            '*air-quality-api.open-meteo.com*' => Http::response([
                'current' => ['us_aqi' => 215, 'pm2_5' => 160, 'time' => now()->toIso8601String()],
            ]),
            '*flood-api.open-meteo.com*' => Http::response(['daily' => ['time' => [], 'river_discharge' => []]]),
        ]);

        $report = $this->getReport();

        $feeds = collect($report->json('feeds'))->keyBy('key');

        $this->assertSame('unavailable', $feeds['usgs-earthquakes']['status']);
        $this->assertSame('ok', $feeds['open-meteo-air']['status']);
        $this->assertSame('danger', collect($report->json('alerts'))->firstWhere('hazard', 'air')['severity']);
    }

    public function test_alerts_are_deduped_capped_and_backward_compatible(): void
    {
        config(['weather.hazards.max_alerts' => 2]);

        $this->fakeQuakes([
            $this->quake(7.4, 12.0, 'Shan State', time() - 600, id: 'us1'),
            $this->quake(7.4, 12.0, 'Shan State', time() - 600, id: 'us1'),
            $this->quake(6.9, 20.0, 'Sagaing', time() - 300, id: 'us2'),
        ]);

        $alerts = $this->getReport()->json('alerts');

        $this->assertCount(2, $alerts);
        // Both quakes are danger-level, so the more recent one leads; the
        // repeated us1 row collapses into a single alert.
        $this->assertSame(['earthquake-us2', 'earthquake-us1'], array_column($alerts, 'key'));

        foreach ($alerts as $alert) {
            foreach (['key', 'category', 'severity', 'title', 'body', 'advice', 'hazard', 'hazard_label', 'icon', 'source'] as $field) {
                $this->assertArrayHasKey($field, $alert);
            }
        }

        $this->assertGreaterThanOrEqual(
            collect($alerts)->firstWhere('key', 'earthquake-us1')['severity_rank'],
            collect($alerts)->firstWhere('key', 'earthquake-us2')['severity_rank'],
        );
    }

    private function getReport()
    {
        return $this->getJson(sprintf(
            '/api/weather?latitude=%.4f&longitude=%.4f',
            self::MANDALAY[0],
            self::MANDALAY[1],
        ))->assertOk();
    }

    /**
     * @param  list<array<string, mixed>>  $features
     */
    private function fakeQuakes(array $features): void
    {
        Http::fake([
            '*earthquake.usgs.gov*' => Http::response(['features' => $features]),
            '*air-quality-api.open-meteo.com*' => Http::response(['current' => ['us_aqi' => 35, 'time' => now()->toIso8601String()]]),
            '*flood-api.open-meteo.com*' => Http::response(['daily' => ['time' => [], 'river_discharge' => []]]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function quake(
        float $magnitude,
        float $depth,
        string $place,
        int $time,
        string $id = 'us0001',
        bool $tsunami = false,
    ): array {
        return [
            'id' => $id,
            'properties' => [
                'mag' => $magnitude,
                'place' => $place,
                'time' => $time * 1000,
                'title' => sprintf('M %.1f earthquake', $magnitude),
                'tsunami' => $tsunami ? 1 : 0,
                'felt' => 120,
                'mmi' => 6.2,
                'status' => 'verified',
                'url' => 'https://earthquake.usgs.gov/earthquakes/eventpage/'.$id,
            ],
            // ~115 km south-east of the test coordinate.
            'geometry' => ['coordinates' => [96.5, 21.0, $depth]],
        ];
    }

    private function fakeRiver(float $baseline, float $peak): void
    {
        $past = [];
        $forward = [];

        for ($day = 10; $day >= 1; $day--) {
            $past[] = now()->subDays($day)->toDateString();
        }

        for ($day = 1; $day <= 7; $day++) {
            $forward[] = now()->addDays($day)->toDateString();
        }

        Http::fake([
            '*earthquake.usgs.gov*' => Http::response(['features' => []]),
            '*air-quality-api.open-meteo.com*' => Http::response(['current' => ['us_aqi' => 35, 'time' => now()->toIso8601String()]]),
            '*flood-api.open-meteo.com*' => Http::response([
                'daily' => [
                    'time' => array_merge($past, $forward),
                    'river_discharge' => array_merge(
                        array_fill(0, count($past), $baseline),
                        array_fill(0, count($forward), $peak),
                    ),
                ],
            ]),
        ]);
    }
}
