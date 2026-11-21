<?php

namespace App\Modules\Weather\Services;

use App\Modules\Weather\Support\FeedCache;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Illuminate\Support\Facades\Http;

/**
 * Smoke, dust and haze from the Open-Meteo air quality grid.
 */
class AirQualityService
{
    /**
     * @var list<array{max: int, label: string, label_myanmar: string}>
     */
    private const BANDS = [
        ['max' => 50, 'label' => 'Good', 'label_myanmar' => 'ကောင်းမွန်'],
        ['max' => 100, 'label' => 'Moderate', 'label_myanmar' => 'အလယ်အလတ်'],
        ['max' => 150, 'label' => 'Unhealthy for sensitive groups', 'label_myanmar' => 'သတိထားသင့်'],
        ['max' => 200, 'label' => 'Unhealthy', 'label_myanmar' => 'ကျန်းမာရေးထိခိုက်'],
        ['max' => 300, 'label' => 'Very unhealthy', 'label_myanmar' => 'အလွန်ထိခိုက်'],
        ['max' => PHP_INT_MAX, 'label' => 'Hazardous', 'label_myanmar' => 'အလွန်အန္တရာယ်ကြီး'],
    ];

    /**
     * @return array{status: string, updated_at: ?string, current: array<string, mixed>, alerts: list<array<string, mixed>>}
     */
    public function forCoordinates(float $latitude, float $longitude): array
    {
        $config = (array) config('weather.hazards.air_quality', []);

        if (! (bool) ($config['enabled'] ?? true) || ! (bool) config('weather.hazards.enabled', true)) {
            return ['status' => 'disabled', 'updated_at' => null, 'current' => [], 'alerts' => []];
        }

        $latitude = round($latitude, 2);
        $longitude = round($longitude, 2);
        $ttl = max(120, (int) ($config['cache_ttl'] ?? 1800));

        $reading = FeedCache::remember(
            sprintf('hazards:air:v1:%.2f:%.2f', $latitude, $longitude),
            $ttl,
            fn () => $this->fetch($latitude, $longitude, (string) ($config['endpoint'] ?? '')),
        );

        if (! $reading['ok'] || ! is_array($reading['value'])) {
            return ['status' => 'unavailable', 'updated_at' => null, 'current' => [], 'alerts' => []];
        }

        $reading = $reading['value'];

        return [
            'status' => 'ok',
            'updated_at' => now()->toIso8601String(),
            'current' => $reading,
            'alerts' => $this->alerts($reading, $config),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetch(float $latitude, float $longitude, string $endpoint): ?array
    {
        try {
            $response = Http::timeout(max(2, (int) config('weather.timeout', 8)))
                ->retry(1, 150)
                ->acceptJson()
                ->get($endpoint ?: 'https://air-quality-api.open-meteo.com/v1/air-quality', [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'current' => 'pm2_5,pm10,us_aqi',
                    'timezone' => 'Asia/Yangon',
                ]);

            if ($response->failed()) {
                return null;
            }

            $current = (array) $response->json('current', []);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        $aqi = isset($current['us_aqi']) ? (int) round((float) $current['us_aqi']) : null;

        if ($aqi === null) {
            return null;
        }

        $band = self::BANDS[count(self::BANDS) - 1];

        foreach (self::BANDS as $candidate) {
            if ($aqi <= $candidate['max']) {
                $band = $candidate;

                break;
            }
        }

        return [
            'us_aqi' => $aqi,
            'pm2_5' => isset($current['pm2_5']) ? round((float) $current['pm2_5'], 1) : null,
            'pm10' => isset($current['pm10']) ? round((float) $current['pm10'], 1) : null,
            'time' => (string) ($current['time'] ?? ''),
            'band' => $band['label'],
            'band_myanmar' => $band['label_myanmar'],
        ];
    }

    /**
     * @param  array<string, mixed>  $reading
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>
     */
    private function alerts(array $reading, array $config): array
    {
        $aqi = (int) $reading['us_aqi'];
        $sensitive = (int) ($config['sensitive_aqi'] ?? 101);
        $unhealthy = (int) ($config['unhealthy_aqi'] ?? 151);

        $severity = $aqi >= 201
            ? HazardAlert::DANGER
            : ($aqi >= $unhealthy
                ? HazardAlert::WARNING
                : ($aqi >= $sensitive ? HazardAlert::WATCH : null));

        if ($severity === null) {
            return [];
        }

        $pm = $reading['pm2_5'] === null ? null : (float) $reading['pm2_5'];

        return [
            HazardAlert::make(
                'air-quality',
                HazardCatalog::AIR,
                $severity,
                sprintf('%s air — AQI %d', $reading['band'], $aqi),
                sprintf('လေထုအရည်အသွေး %s (AQI %d)', (string) $reading['band_myanmar'], $aqi),
                sprintf(
                    'Air quality index is %d (%s)%s. Limit long outdoor efforts and cover your nose and mouth if you must stay out.',
                    $aqi,
                    $reading['band'],
                    $pm === null ? '' : sprintf(', with PM2.5 at %s µg/m³', number_format($pm, 1)),
                ),
                [
                    'value' => (float) $aqi,
                    'unit' => 'AQI',
                    'starts_at' => $reading['time'] ?: null,
                    'source' => 'Open-Meteo',
                    'advice' => $severity === HazardAlert::DANGER
                        ? [
                            'Stay indoors with windows shut and cancel outdoor exercise.',
                            'Wear a fitted mask outdoors and keep relief from smoke for children and elders.',
                        ]
                        : [
                            'Shorten outdoor runs and avoid burning waste or fields.',
                            'Keep a mask handy if you are sensitive to dust or smoke.',
                        ],
                ],
            ),
        ];
    }
}
