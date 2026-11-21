<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The coverage list has to admit when nothing is watching a hazard.
 */
class HazardCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['error' => true], 500)]);
    }

    public function test_coverage_names_the_hazards_that_are_only_watched_by_staff(): void
    {
        $coverage = $this->coverage();

        $this->assertSame('unavailable', $this->statusOf($coverage, 'earthquake'));
        $this->assertSame('unavailable', $this->statusOf($coverage, 'landslide'));
        $this->assertSame('manual', $this->statusOf($coverage, 'volcano'));
        $this->assertSame('manual', $this->statusOf($coverage, 'drought'));
        $this->assertSame('degraded', $this->statusOf($coverage, 'rain'));

        foreach ($coverage as $hazard) {
            $this->assertNotSame('', $hazard['note'], $hazard['key'].' carries no explanation');
            $this->assertNotEmpty($hazard['sources'], $hazard['key'].' names no source');
        }
    }

    public function test_switching_the_disaster_feeds_off_stops_claiming_those_hazards(): void
    {
        config(['weather.hazards.enabled' => false]);

        $coverage = $this->coverage();

        $this->assertSame('disabled', $this->statusOf($coverage, 'earthquake'));
        $this->assertSame('disabled', $this->statusOf($coverage, 'air'));
        $this->assertSame('disabled', $this->statusOf($coverage, 'volcano'));
        $this->assertSame('degraded', $this->statusOf($coverage, 'rain'));
    }

    public function test_a_switched_off_single_feed_only_costs_its_own_hazards(): void
    {
        config(['weather.hazards.air_quality.enabled' => false]);

        $coverage = $this->coverage();

        $this->assertSame('disabled', $this->statusOf($coverage, 'air'));
        $this->assertSame('manual', $this->statusOf($coverage, 'volcano'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function coverage(): array
    {
        return $this->getJson('/api/weather?city=yangon')->assertOk()->json('coverage');
    }

    /**
     * @param  list<array<string, mixed>>  $coverage
     */
    private function statusOf(array $coverage, string $hazard): string
    {
        return (string) collect($coverage)->firstWhere('key', $hazard)['status'];
    }
}
