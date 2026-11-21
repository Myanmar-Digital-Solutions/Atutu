<?php

namespace App\Modules\Weather\Services;

use App\Modules\Weather\Support\FeedCache;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * River flow from the Open-Meteo flood grid, compared against its own baseline.
 *
 * Discharge is read from whichever grid cell covers the coordinate, so a spike
 * only becomes an alert once the water is both large and unusual for that spot.
 */
class RiverService
{
    /**
     * @return array{status: string, updated_at: ?string, river: array<string, mixed>, alerts: list<array<string, mixed>>}
     */
    public function forCoordinates(float $latitude, float $longitude): array
    {
        $config = (array) config('weather.hazards.river', []);

        if (! (bool) ($config['enabled'] ?? true) || ! (bool) config('weather.hazards.enabled', true)) {
            return ['status' => 'disabled', 'updated_at' => null, 'river' => [], 'alerts' => []];
        }

        $latitude = round($latitude, 2);
        $longitude = round($longitude, 2);
        $ttl = max(300, (int) ($config['cache_ttl'] ?? 10800));

        $river = FeedCache::remember(
            sprintf('hazards:river:v1:%.2f:%.2f', $latitude, $longitude),
            $ttl,
            fn () => $this->fetch($latitude, $longitude, $config),
        );

        if (! $river['ok'] || ! is_array($river['value'])) {
            return ['status' => 'unavailable', 'updated_at' => null, 'river' => [], 'alerts' => []];
        }

        $river = $river['value'];

        return [
            'status' => 'ok',
            'updated_at' => now()->toIso8601String(),
            'river' => $river,
            'alerts' => $this->alerts($river, $config),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function fetch(float $latitude, float $longitude, array $config): ?array
    {
        $baselineDays = max(3, min(35, (int) ($config['baseline_days'] ?? 10)));

        try {
            $response = Http::timeout(max(2, (int) config('weather.timeout', 8)))
                ->retry(1, 150)
                ->acceptJson()
                ->get((string) ($config['endpoint'] ?? 'https://flood-api.open-meteo.com/v1/flood'), [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'daily' => 'river_discharge',
                    'timezone' => 'Asia/Yangon',
                    'past_days' => $baselineDays,
                    'forecast_days' => 7,
                ]);

            if ($response->failed()) {
                return null;
            }

            $dates = (array) $response->json('daily.time', []);
            $flows = (array) $response->json('daily.river_discharge', []);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        $today = CarbonImmutable::now('Asia/Yangon')->toDateString();
        $past = [];
        $forward = [];

        foreach ($dates as $index => $date) {
            $value = $flows[$index] ?? null;

            if ($value === null || ! is_numeric($value)) {
                continue;
            }

            if ((string) $date > $today) {
                $forward[] = ['date' => (string) $date, 'discharge' => round((float) $value, 1)];
                continue;
            }

            $past[] = ['date' => (string) $date, 'discharge' => round((float) $value, 1)];
        }

        if ($past === []) {
            return null;
        }

        $baseline = $this->median(array_column($past, 'discharge'));
        $peak = $forward === [] ? 0.0 : max(array_column($forward, 'discharge'));
        $latest = (float) $past[count($past) - 1]['discharge'];

        return [
            'latest_cms' => $latest,
            'peak_cms' => round($peak, 1),
            'baseline_cms' => round($baseline, 1),
            'ratio' => $baseline > 0 ? round($peak / $baseline, 2) : null,
            'trend' => $peak > $latest * 1.15 ? 'rising' : ($peak < $latest * 0.85 ? 'falling' : 'steady'),
            'observed' => array_slice($past, -$baselineDays),
            'forecast' => $forward,
        ];
    }

    /**
     * @param  array<string, mixed>  $river
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>
     */
    private function alerts(array $river, array $config): array
    {
        $peak = (float) $river['peak_cms'];
        $ratio = $river['ratio'] === null ? 0.0 : (float) $river['ratio'];
        $floor = (float) ($config['min_discharge_cms'] ?? 200);
        $spike = (float) ($config['spike_ratio'] ?? 2.5);

        if ($peak < $floor || $ratio < $spike) {
            return [];
        }

        $severity = $ratio >= $spike * 2 ? HazardAlert::DANGER : HazardAlert::WARNING;

        return [
            HazardAlert::make(
                'river-surge',
                HazardCatalog::FLOOD,
                $severity,
                sprintf('River flow %.0f%% above normal', max(0, ($ratio - 1) * 100)),
                'မြစ်ရေ ပုံမှန်ထက် အလွန်မြင့်တက်နေသည်',
                sprintf(
                    'River discharge near you is forecast to peak at %s m³/s against a recent baseline of %s m³/s. Banks and low roads can overflow quickly.',
                    number_format($peak),
                    number_format((float) $river['baseline_cms']),
                ),
                [
                    'date' => (string) ($river['forecast'][0]['date'] ?? CarbonImmutable::now('Asia/Yangon')->toDateString()),
                    'value' => $peak,
                    'unit' => 'm³/s',
                    'source' => 'Open-Meteo flood grid',
                    'advice' => $severity === HazardAlert::DANGER
                        ? [
                            'Move vehicles, livestock and valuables away from the river bank now.',
                            'Do not cross flooded bridges, culverts or fords — even shallow water moves fast.',
                        ]
                        : [
                            'Watch river-side roads and delay trips through known overflow points.',
                            'Keep an eye on neighbours whose homes sit closest to the water.',
                        ],
                ],
            ),
        ];
    }

    /**
     * @param  list<float|int|string>  $values
     */
    private function median(array $values): float
    {
        $values = array_values(array_map('floatval', $values));
        sort($values);
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }
}
