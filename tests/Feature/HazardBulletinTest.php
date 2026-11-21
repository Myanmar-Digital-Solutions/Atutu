<?php

namespace Tests\Feature;

use App\Modules\Weather\Models\HazardBulletin;
use App\Modules\Weather\Services\BulletinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Hazards with no machine feed reach the disaster report as operator bulletins.
 */
class HazardBulletinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Every upstream is unreachable here on purpose: the bulletin path must
        // stand on its own when the feeds are degraded.
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => true], 500)]);
    }

    public function test_a_national_bulletin_reaches_the_merged_alert_list(): void
    {
        $bulletin = $this->bulletin([
            'hazard' => 'volcano',
            'severity' => 'danger',
            'title' => 'Mount Popa seismic unrest — exclusion zone in force',
            'title_myanmar' => 'ပုပ္ပါးတောင် လှုပ်ရှားမှု',
            'body' => 'A 5 km exclusion zone applies to the eastern flank.',
            'place' => 'Mandalay Region',
            'advice' => ['Do not climb or camp on the eastern flank.', 'Wear a mask if ash falls; seal water tanks.'],
            'radius_km' => 0,
        ]);

        $response = $this->getJson('/api/weather?city=yangon')->assertOk();

        $alert = collect($response->json('alerts'))
            ->firstWhere('key', 'bulletin:'.$bulletin->id);

        $this->assertNotNull($alert, 'the bulletin should be merged into the alert list');
        $this->assertSame('volcano', $alert['hazard']);
        $this->assertSame('danger', $alert['severity']);
        $this->assertSame('ပုပ္ပါးတောင် လှုပ်ရှားမှု', $alert['title_myanmar']);
        $this->assertSame('Department of Meteorology and Hydrology', $alert['source']);
        $this->assertCount(2, $alert['advice']);

        $this->assertSame(
            $bulletin->id,
            collect($response->json('bulletins'))->firstWhere('id', $bulletin->id)['id'] ?? null,
        );
    }

    public function test_a_danger_bulletin_outranks_a_roadside_pond(): void
    {
        $this->bulletin([
            'hazard' => 'rain',
            'severity' => 'watch',
            'title' => 'Brief showers expected',
        ]);

        $danger = $this->bulletin([
            'hazard' => 'tsunami',
            'severity' => 'danger',
            'title' => 'Sea-level surge along the coast',
        ]);

        $alerts = $this->getJson('/api/weather?city=yangon')->assertOk()->json('alerts');

        $this->assertSame('bulletin:'.$danger->id, $alerts[0]['key']);
    }

    public function test_a_bulletin_only_covers_members_inside_its_radius(): void
    {
        $rakhine = $this->bulletin([
            'hazard' => 'tsunami',
            'severity' => 'warning',
            'title' => 'Sea-level surge reported in Rakhine',
            'place' => 'Rakhine State',
            'lat' => 20.15,
            'lng' => 92.9,
            'radius_km' => 60,
        ]);

        $near = app(BulletinService::class)->forCoordinates(20.17, 92.95);
        $far = app(BulletinService::class)->forCoordinates(16.8661, 96.1951);

        $this->assertSame(['bulletin:'.$rakhine->id], array_column($near['alerts'], 'key'));
        $this->assertSame([], array_column($far['alerts'], 'key'));
        $this->assertEqualsWithDelta(6.4, $near['bulletins'][0]['distance_km'], 1.5);
    }

    public function test_hidden_future_and_expired_bulletins_stay_out(): void
    {
        $this->bulletin(['title' => 'Draft bulletin', 'is_active' => false]);
        $this->bulletin(['title' => 'Bulletin from next week', 'published_at' => now()->addWeek()]);
        $this->bulletin(['title' => 'Bulletin that lapsed', 'expires_at' => now()->subHour()]);

        $this->assertSame([], array_column(app(BulletinService::class)->forCoordinates(16.86, 96.19)['alerts'], 'key'));

        $report = $this->getJson('/api/weather?city=yangon')->assertOk();

        $this->assertSame([], $report->json('bulletins'));
        $this->assertSame('ok', collect($report->json('feeds'))->firstWhere('key', 'operator-bulletins')['status']);
    }

    public function test_the_bulletin_feed_can_be_switched_off(): void
    {
        config(['weather.hazards.bulletins.enabled' => false]);

        $this->bulletin(['title' => 'Ignored bulletin']);

        $report = $this->getJson('/api/weather?city=yangon')->assertOk();

        $this->assertSame([], $report->json('bulletins'));
        $this->assertSame('disabled', collect($report->json('feeds'))->firstWhere('key', 'operator-bulletins')['status']);
    }

    public function test_the_report_still_serves_bulletins_when_every_feed_is_down(): void
    {
        $this->bulletin(['hazard' => 'drought', 'severity' => 'warning', 'title' => 'Water rationing in Magway']);

        $report = $this->getJson('/api/weather?city=yangon')->assertOk();

        $this->assertSame('sample', $report->json('source'));
        $this->assertSame('unavailable', collect($report->json('feeds'))->firstWhere('key', 'usgs-earthquakes')['status']);
        $this->assertCount(1, $report->json('bulletins'));
        $this->assertNotEmpty($report->json('alerts'));
        $this->assertNotEmpty($report->json('coverage'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function bulletin(array $attributes): HazardBulletin
    {
        return HazardBulletin::query()->create(array_merge([
            'hazard' => 'flood',
            'severity' => 'warning',
            'title' => 'Test bulletin',
            'body' => 'Test body.',
            'advice' => ['Move to higher ground.'],
            'place' => 'Yangon Region',
            'source_name' => 'Department of Meteorology and Hydrology',
            'published_at' => now()->subHours(2),
            'expires_at' => now()->addDays(2),
            'is_active' => true,
        ], $attributes));
    }
}
