<?php

namespace Tests\Unit;

use App\Modules\Weather\Support\HazardCatalog;
use App\Modules\Weather\Support\HazardFeeds;
use PHPUnit\Framework\TestCase;

/**
 * The "hazards we monitor" list may only claim a hazard something can announce.
 */
class HazardFeedsTest extends TestCase
{
    public function test_every_hazard_has_a_source_that_can_announce_it(): void
    {
        $orphans = array_values(array_filter(
            HazardCatalog::keys(),
            static fn (string $hazard): bool => HazardFeeds::sourcesFor($hazard) === [],
        ));

        $this->assertSame([], $orphans, 'Hazards with no source: '.json_encode($orphans));
    }

    public function test_a_hazard_with_only_the_bulletin_desk_is_reported_as_manual(): void
    {
        $coverage = HazardFeeds::coverage($this->statuses([HazardFeeds::FORECAST => 'unavailable']));

        $this->assertSame('manual', $this->row($coverage, 'volcano')['status']);
        $this->assertSame('manual', $this->row($coverage, 'drought')['status']);
        $this->assertStringContainsString('bulletins', $this->row($coverage, 'volcano')['note']);
    }

    public function test_a_machine_feed_outranks_the_bulletin_desk(): void
    {
        $coverage = HazardFeeds::coverage($this->statuses());

        $this->assertSame('live', $this->row($coverage, 'cyclone')['status']);

        $fallback = HazardFeeds::coverage($this->statuses([
            HazardFeeds::FORECAST => 'unavailable',
            HazardFeeds::BULLETINS => 'disabled',
        ]));

        $this->assertSame('unavailable', $this->row($fallback, 'cyclone')['status']);
    }

    public function test_a_feed_on_fallback_data_is_not_claimed_as_live(): void
    {
        $coverage = HazardFeeds::coverage($this->statuses([
            HazardFeeds::FORECAST => 'degraded',
            HazardFeeds::RIVER => 'unavailable',
        ]));

        $this->assertSame('degraded', $this->row($coverage, 'rain')['status']);
        $this->assertSame('degraded', $this->row($coverage, 'flood')['status']);
    }

    public function test_a_switched_off_feed_reports_its_hazards_as_disabled(): void
    {
        $coverage = HazardFeeds::coverage($this->statuses([
            HazardFeeds::FORECAST => 'ok',
            HazardFeeds::EARTHQUAKE => 'disabled',
            HazardFeeds::AIR => 'disabled',
            HazardFeeds::RIVER => 'disabled',
            HazardFeeds::LANDSLIDE => 'disabled',
            HazardFeeds::BULLETINS => 'disabled',
        ]));

        $this->assertSame('disabled', $this->row($coverage, 'earthquake')['status']);
        $this->assertSame('disabled', $this->row($coverage, 'air')['status']);
        $this->assertSame('live', $this->row($coverage, 'rain')['status']);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function statuses(array $overrides = []): array
    {
        return array_merge(
            array_fill_keys(array_keys(HazardFeeds::all()), 'ok'),
            $overrides,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $coverage
     * @return array<string, mixed>
     */
    private function row(array $coverage, string $hazard): array
    {
        foreach ($coverage as $row) {
            if ($row['key'] === $hazard) {
                return $row;
            }
        }

        $this->fail("{$hazard} is missing from the coverage list");
    }
}
