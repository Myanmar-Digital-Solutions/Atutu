<?php

namespace App\Modules\Weather\Services;

use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use App\Modules\Weather\Support\HazardFeeds;

/**
 * Assembles the disaster report a member actually sees.
 *
 * The forecast drives the weather-side alerts; earthquakes, river surges and
 * smoke come from their own feeds; landslide exposure is derived from terrain
 * and rain; and hazards with no feed at all arrive as operator bulletins.
 * Every alert lands in one severity-sorted list, and each feed reports its own
 * status so a dead source never blanks the screen or silently pretends to be
 * calm.
 */
class DisasterReportService
{
    public function __construct(
        private readonly WeatherService $weather,
        private readonly EarthquakeService $earthquakes,
        private readonly AirQualityService $air,
        private readonly RiverService $river,
        private readonly LandslideService $landslide,
        private readonly BulletinService $bulletins,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forCity(string $key): array
    {
        return $this->compose($this->weather->forCity($key));
    }

    /**
     * @return array<string, mixed>
     */
    public function forCoordinates(float $latitude, float $longitude): array
    {
        return $this->compose($this->weather->forCoordinates($latitude, $longitude));
    }

    /**
     * @param  array<string, mixed>  $forecast
     * @return array<string, mixed>
     */
    private function compose(array $forecast): array
    {
        $location = (array) ($forecast['location'] ?? []);
        $latitude = (float) ($location['latitude'] ?? 0);
        $longitude = (float) ($location['longitude'] ?? 0);

        $enabled = (bool) config('weather.hazards.enabled', true);

        $quakes = $enabled
            ? $this->earthquakes->near($latitude, $longitude)
            : ['status' => 'disabled', 'updated_at' => null, 'events' => [], 'alerts' => []];

        $air = $enabled
            ? $this->air->forCoordinates($latitude, $longitude)
            : ['status' => 'disabled', 'updated_at' => null, 'current' => [], 'alerts' => []];

        $river = $enabled
            ? $this->river->forCoordinates($latitude, $longitude)
            : ['status' => 'disabled', 'updated_at' => null, 'river' => [], 'alerts' => []];

        $slopes = $enabled
            ? $this->landslide->assess($latitude, $longitude, (array) ($forecast['hourly'] ?? []))
            : ['status' => 'disabled', 'updated_at' => null, 'landslide' => [], 'alerts' => []];

        $bulletins = $enabled
            ? $this->bulletins->forCoordinates($latitude, $longitude)
            : ['status' => 'disabled', 'updated_at' => null, 'bulletins' => [], 'alerts' => []];

        $statuses = [
            HazardFeeds::FORECAST => ($forecast['source'] ?? '') === 'sample' ? HazardFeeds::DEGRADED : HazardFeeds::OK,
            HazardFeeds::EARTHQUAKE => (string) $quakes['status'],
            HazardFeeds::AIR => (string) $air['status'],
            HazardFeeds::RIVER => (string) $river['status'],
            HazardFeeds::LANDSLIDE => (string) $slopes['status'],
            HazardFeeds::BULLETINS => (string) $bulletins['status'],
        ];

        $forecast['alerts'] = $this->merge(array_merge(
            (array) ($forecast['alerts'] ?? []),
            $quakes['alerts'],
            $air['alerts'],
            $river['alerts'],
            $slopes['alerts'],
            $bulletins['alerts'],
        ));

        $forecast['hazards'] = $this->hazardSummary($forecast['alerts']);
        $forecast['alert_summary'] = $this->severitySummary($forecast['alerts']);
        $forecast['earthquakes'] = $quakes['events'];
        $forecast['air_quality'] = $air['current'];
        $forecast['river'] = $river['river'];
        $forecast['landslide'] = $slopes['landslide'];
        $forecast['bulletins'] = $bulletins['bulletins'];
        $forecast['coverage'] = HazardFeeds::coverage($statuses);
        $forecast['feeds'] = HazardFeeds::report($statuses, [
            HazardFeeds::EARTHQUAKE => count($quakes['events']),
            HazardFeeds::BULLETINS => count($bulletins['bulletins']),
        ]);
        $forecast['disclaimer'] = $enabled
            ? 'Alerts are generated from public forecast and monitoring feeds. They are not official government warnings — follow local authorities first.'
            : 'Disaster feeds are switched off, so only forecast-derived weather alerts are shown.';

        return $forecast;
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @return list<array<string, mixed>>
     */
    private function merge(array $alerts): array
    {
        $unique = [];

        foreach ($alerts as $alert) {
            if (! is_array($alert) || ! isset($alert['key'])) {
                continue;
            }

            $unique[(string) $alert['key']] = $alert;
        }

        $alerts = array_values($unique);

        usort($alerts, static fn (array $a, array $b): int => HazardAlert::sortKey($a) <=> HazardAlert::sortKey($b));

        $cap = max(1, (int) config('weather.hazards.max_alerts', 12));

        return array_slice($alerts, 0, $cap);
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @return list<array<string, mixed>>
     */
    private function hazardSummary(array $alerts): array
    {
        $counts = [];

        foreach ($alerts as $alert) {
            $hazard = (string) ($alert['hazard'] ?? 'unknown');
            $counts[$hazard] = ($counts[$hazard] ?? 0) + 1;
        }

        $summary = [];

        foreach ($counts as $hazard => $count) {
            $summary[] = [
                'key' => $hazard,
                'label' => HazardCatalog::label($hazard),
                'label_myanmar' => HazardCatalog::labelMyanmar($hazard),
                'icon' => HazardCatalog::get($hazard)['icon'] ?? 'warning',
                'count' => $count,
            ];
        }

        usort($summary, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $summary;
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @return array{danger: int, warning: int, watch: int, total: int}
     */
    private function severitySummary(array $alerts): array
    {
        $summary = ['danger' => 0, 'warning' => 0, 'watch' => 0, 'total' => count($alerts)];

        foreach ($alerts as $alert) {
            $severity = (string) ($alert['severity'] ?? '');

            if (isset($summary[$severity])) {
                $summary[$severity]++;
            }
        }

        return $summary;
    }
}
