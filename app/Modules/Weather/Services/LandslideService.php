<?php

namespace App\Modules\Weather\Services;

use App\Modules\Weather\Support\FeedCache;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Illuminate\Support\Facades\Http;

/**
 * Landslide exposure derived from local terrain relief plus incoming rain.
 *
 * There is no landslide feed for Myanmar, so this estimates the two things that
 * actually drive it: how steep the ground immediately around you is, sampled
 * from the elevation grid at four points on a compass rose, and how much rain
 * is arriving over the next three days. Flat districts stay silent; only steep,
 * wet ground raises an alert.
 */
class LandslideService
{
    /**
     * @param  list<array<string, mixed>>  $hourly
     * @return array{status: string, updated_at: ?string, landslide: array<string, mixed>, alerts: list<array<string, mixed>>}
     */
    public function assess(float $latitude, float $longitude, array $hourly): array
    {
        $config = (array) config('weather.hazards.landslide', []);

        if (! (bool) ($config['enabled'] ?? false) || ! (bool) config('weather.hazards.enabled', true)) {
            return ['status' => 'disabled', 'updated_at' => null, 'landslide' => [], 'alerts' => []];
        }

        $sampleKm = max(0.5, min(20.0, (float) ($config['sample_km'] ?? 2.5)));
        $ttl = max(3600, (int) ($config['cache_ttl'] ?? 86400));

        $terrain = FeedCache::remember(
            sprintf('hazards:terrain:v1:%.3f:%.3f:%.1f', $latitude, $longitude, $sampleKm),
            $ttl,
            fn () => $this->fetchTerrain($latitude, $longitude, $sampleKm),
        );

        if (! $terrain['ok'] || ! is_array($terrain['value'])) {
            return ['status' => 'unavailable', 'updated_at' => null, 'landslide' => [], 'alerts' => []];
        }

        $landslide = $this->score($terrain['value'], $hourly, $config);

        return [
            'status' => 'ok',
            'updated_at' => now()->toIso8601String(),
            'landslide' => $landslide,
            'alerts' => $this->alerts($landslide),
        ];
    }

    /**
     * @return array{elevations: list<float>, relief_m: float, slope_percent: float, base_elevation_m: float}|null
     */
    private function fetchTerrain(float $latitude, float $longitude, float $sampleKm): ?array
    {
        $deltaDeg = $sampleKm / 111.0;
        $lngDelta = $sampleKm / max(20.0, 111.0 * cos(deg2rad($latitude)));

        $points = [
            [$latitude, $longitude],
            [$latitude + $deltaDeg, $longitude],
            [$latitude - $deltaDeg, $longitude],
            [$latitude, $longitude + $lngDelta],
            [$latitude, $longitude - $lngDelta],
        ];

        try {
            $response = Http::timeout(max(2, (int) config('weather.timeout', 8)))
                ->retry(1, 150)
                ->acceptJson()
                ->get((string) config('weather.hazards.landslide.endpoint', 'https://api.open-meteo.com/v1/elevation'), [
                    'latitude' => implode(',', array_map(static fn (array $p) => sprintf('%.4f', $p[0]), $points)),
                    'longitude' => implode(',', array_map(static fn (array $p) => sprintf('%.4f', $p[1]), $points)),
                ]);

            if ($response->failed()) {
                return null;
            }

            $elevations = array_values(array_filter(
                (array) $response->json('elevation', []),
                static fn ($value) => is_numeric($value),
            ));
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        if (count($elevations) < 3) {
            return null;
        }

        $elevations = array_map('floatval', $elevations);
        $relief = round(max($elevations) - min($elevations), 1);

        return [
            'elevations' => $elevations,
            'base_elevation_m' => round($elevations[0], 1),
            'relief_m' => $relief,
            'slope_percent' => round($relief / ($sampleKm * 2 * 1000) * 100, 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $terrain
     * @param  list<array<string, mixed>>  $hourly
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function score(array $terrain, array $hourly, array $config): array
    {
        $relief = (float) $terrain['relief_m'];
        $slope = (float) $terrain['slope_percent'];

        $steepFloor = (float) ($config['min_relief_m'] ?? 60);
        $rainDanger = (float) ($config['rain_danger_mm'] ?? 120);
        $rainWarning = (float) ($config['rain_warning_mm'] ?? 60);
        $rainWatch = (float) ($config['rain_watch_mm'] ?? 30);

        $rain24 = $this->rainfall($hourly, 24);
        $rain72 = $this->rainfall($hourly, 72);

        // Rain over three days does most of the work; a soaking in a day is the
        // sharper trigger, so both windows are scored and the worse one wins.
        $rainScore = max(
            min(100.0, $rain24 / max(1.0, $rainDanger) * 100),
            min(100.0, $rain72 / max(1.0, $rainDanger * 2.2) * 100),
        );

        $steep = $relief < $steepFloor ? 0.0 : min(100.0, $slope / 30.0 * 100);
        $risk = (int) round(min(100.0, 0.6 * $steep + 0.4 * $rainScore));

        return [
            'relief_m' => $relief,
            'slope_percent' => $slope,
            'base_elevation_m' => $terrain['base_elevation_m'],
            'rain_24h_mm' => round($rain24, 1),
            'rain_72h_mm' => round($rain72, 1),
            'risk' => $relief < $steepFloor ? 0 : $risk,
            'level' => $relief < $steepFloor ? 'low' : $this->level($risk, $steep, $rain24, $rainWarning, $rainWatch),
        ];
    }

    private function level(int $risk, float $steep, float $rain24, float $rainWarning, float $rainWatch): string
    {
        if ($risk >= 70 || ($steep >= 80 && $rain24 >= $rainWarning)) {
            return 'danger';
        }

        if ($risk >= 45 || ($steep >= 50 && $rain24 >= $rainWatch)) {
            return 'warning';
        }

        return $risk >= 25 ? 'watch' : 'low';
    }

    /**
     * @param  list<array<string, mixed>>  $hourly
     */
    private function rainfall(array $hourly, int $hours): float
    {
        $total = 0.0;

        foreach (array_slice($hourly, 0, $hours) as $row) {
            $total += max(0.0, (float) ($row['precipitation'] ?? 0));
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $landslide
     * @return list<array<string, mixed>>
     */
    private function alerts(array $landslide): array
    {
        $level = (string) $landslide['level'];

        if (! in_array($level, [HazardAlert::WATCH, HazardAlert::WARNING, HazardAlert::DANGER], true)) {
            return [];
        }

        $severity = match ($level) {
            'danger' => HazardAlert::DANGER,
            'warning' => HazardAlert::WARNING,
            default => HazardAlert::WATCH,
        };

        return [
            HazardAlert::make(
                'landslide-'.$severity,
                HazardCatalog::LANDSLIDE,
                $severity,
                sprintf('Landslide risk %s on steep ground', $severity === HazardAlert::DANGER ? 'high' : ($severity === HazardAlert::WARNING ? 'elevated' : ' developing')),
                'မြေပြစ်ကျဆင်းမှု အန္တရာယ်',
                sprintf(
                    'The ground around you drops %s m across %s and %s mm of rain is expected in the next 24 hours. Saturated slopes give way without warning, especially along cuttings and hill roads.',
                    number_format((float) $landslide['relief_m'], 0),
                    number_format((float) $landslide['slope_percent'], 0).'% average slope',
                    number_format((float) $landslide['rain_24h_mm'], 0),
                ),
                [
                    'value' => (int) $landslide['risk'],
                    'unit' => 'risk index',
                    'source' => 'Open-Meteo elevation grid + forecast rain',
                    'advice' => $severity === HazardAlert::DANGER
                        ? [
                            'Avoid hill roads, cuttings and valleys below steep slopes during and after heavy rain.',
                            'If you live below a slope, move to solid ground on the same level as the ridge, not downslope.',
                            'Watch for new cracks in the ground, tilting trees or muddy water — those are the warning signs.',
                        ]
                        : [
                            'Postpone trips along hill roads if rain is heavy, and do not stop beneath steep cuttings.',
                            'Check drains and slope faces around your home before the heaviest rain arrives.',
                        ],
                ],
            ),
        ];
    }
}
