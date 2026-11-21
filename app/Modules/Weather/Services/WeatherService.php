<?php

namespace App\Modules\Weather\Services;

use App\Modules\Shared\Support\GeoService;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WeatherService
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * @var array<int, array{label: string, kind: string}>
     */
    private const CONDITIONS = [
        0 => ['label' => 'Clear sky', 'kind' => 'clear'],
        1 => ['label' => 'Mainly clear', 'kind' => 'clear'],
        2 => ['label' => 'Partly cloudy', 'kind' => 'cloud'],
        3 => ['label' => 'Overcast', 'kind' => 'cloud'],
        45 => ['label' => 'Fog', 'kind' => 'fog'],
        48 => ['label' => 'Rime fog', 'kind' => 'fog'],
        51 => ['label' => 'Light drizzle', 'kind' => 'rain'],
        53 => ['label' => 'Drizzle', 'kind' => 'rain'],
        55 => ['label' => 'Heavy drizzle', 'kind' => 'rain'],
        56 => ['label' => 'Freezing drizzle', 'kind' => 'rain'],
        57 => ['label' => 'Freezing drizzle', 'kind' => 'rain'],
        61 => ['label' => 'Light rain', 'kind' => 'rain'],
        63 => ['label' => 'Rain', 'kind' => 'rain'],
        65 => ['label' => 'Heavy rain', 'kind' => 'rain'],
        66 => ['label' => 'Freezing rain', 'kind' => 'rain'],
        67 => ['label' => 'Freezing rain', 'kind' => 'rain'],
        71 => ['label' => 'Light snow', 'kind' => 'snow'],
        73 => ['label' => 'Snow', 'kind' => 'snow'],
        75 => ['label' => 'Heavy snow', 'kind' => 'snow'],
        77 => ['label' => 'Snow grains', 'kind' => 'snow'],
        80 => ['label' => 'Light showers', 'kind' => 'rain'],
        81 => ['label' => 'Showers', 'kind' => 'rain'],
        82 => ['label' => 'Violent showers', 'kind' => 'rain'],
        85 => ['label' => 'Snow showers', 'kind' => 'snow'],
        86 => ['label' => 'Heavy snow showers', 'kind' => 'snow'],
        95 => ['label' => 'Thunderstorm', 'kind' => 'storm'],
        96 => ['label' => 'Thunderstorm with hail', 'kind' => 'storm'],
        99 => ['label' => 'Severe thunderstorm with hail', 'kind' => 'storm'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function forCoordinates(float $latitude, float $longitude, ?array $location = null): array
    {
        $latitude = round($latitude, 2);
        $longitude = round($longitude, 2);
        $cacheKey = sprintf('weather:v1:%.2f:%.2f', $latitude, $longitude);

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $forecast = $this->fetchLive($latitude, $longitude);
        } catch (\Throwable $exception) {
            if (! (bool) config('weather.sample_fallback', true)) {
                throw $exception;
            }

            $forecast = $this->sample($latitude, $longitude);
        }

        $forecast['location'] = $this->location($latitude, $longitude, $location);
        $forecast['cities'] = $this->cities();
        $forecast['alerts'] = $this->forecastAlerts($forecast['daily'], $forecast['hourly']);

        $ttl = $forecast['source'] === 'sample'
            ? max(15, (int) config('weather.sample_ttl', 60))
            : max(60, (int) config('weather.cache_ttl', 900));

        Cache::put($cacheKey, $forecast, $ttl);

        return $forecast;
    }

    /**
     * @return array<string, mixed>
     */
    public function forCity(string $key): array
    {
        $city = collect($this->cities())->firstWhere('key', $key)
            ?? collect($this->cities())->firstWhere('key', config('weather.default_city'))
            ?? $this->cities()[0];

        return $this->forCoordinates((float) $city['latitude'], (float) $city['longitude'], $city);
    }

    /**
     * @return list<array{key: string, name: string, myanmar: string, latitude: float, longitude: float}>
     */
    public function cities(): array
    {
        return array_map(fn (array $city) => [
            'key' => (string) $city['key'],
            'name' => (string) $city['name'],
            'myanmar' => (string) $city['myanmar'],
            'latitude' => (float) $city['latitude'],
            'longitude' => (float) $city['longitude'],
        ], (array) config('weather.cities', []));
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchLive(float $latitude, float $longitude): array
    {
        $response = Http::timeout(max(2, (int) config('weather.timeout', 8)))
            ->retry(1, 150)
            ->acceptJson()
            ->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,wind_direction_10m,precipitation',
                'hourly' => 'temperature_2m,precipitation_probability,precipitation,weather_code',
                'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,sunrise,sunset',
                'timezone' => 'Asia/Yangon',
                'forecast_days' => 7,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Weather upstream returned '.$response->status());
        }

        $payload = $response->json();

        if (! is_array($payload) || ! isset($payload['current'], $payload['hourly'], $payload['daily'])) {
            throw new RuntimeException('Weather upstream returned an unexpected payload.');
        }

        $current = $payload['current'];
        $condition = self::CONDITIONS[(int) ($current['weather_code'] ?? 0)] ?? ['label' => 'Unknown', 'kind' => 'cloud'];

        $hourly = [];
        $times = (array) ($payload['hourly']['time'] ?? []);

        foreach ($times as $index => $time) {
            $code = (int) ($payload['hourly']['weather_code'][$index] ?? 0);
            $meta = self::CONDITIONS[$code] ?? ['label' => 'Unknown', 'kind' => 'cloud'];
            $hourly[] = [
                'time' => (string) $time,
                'temperature' => $this->round($payload['hourly']['temperature_2m'][$index] ?? null),
                'precipitation_probability' => (int) ($payload['hourly']['precipitation_probability'][$index] ?? 0),
                'precipitation' => $this->round($payload['hourly']['precipitation'][$index] ?? null),
                'code' => $code,
                'condition' => $meta['label'],
                'kind' => $meta['kind'],
            ];
        }

        $daily = [];
        $dates = (array) ($payload['daily']['time'] ?? []);

        foreach ($dates as $index => $date) {
            $code = (int) ($payload['daily']['weather_code'][$index] ?? 0);
            $meta = self::CONDITIONS[$code] ?? ['label' => 'Unknown', 'kind' => 'cloud'];
            $daily[] = [
                'date' => (string) $date,
                'code' => $code,
                'condition' => $meta['label'],
                'kind' => $meta['kind'],
                'min' => $this->round($payload['daily']['temperature_2m_min'][$index] ?? null),
                'max' => $this->round($payload['daily']['temperature_2m_max'][$index] ?? null),
                'precipitation_sum' => $this->round($payload['daily']['precipitation_sum'][$index] ?? null),
                'precipitation_probability' => (int) ($payload['daily']['precipitation_probability_max'][$index] ?? 0),
                'wind_max' => $this->round($payload['daily']['wind_speed_10m_max'][$index] ?? null),
                'sunrise' => (string) ($payload['daily']['sunrise'][$index] ?? ''),
                'sunset' => (string) ($payload['daily']['sunset'][$index] ?? ''),
            ];
        }

        $now = CarbonImmutable::now();
        $upcoming = array_values(array_filter(
            $hourly,
            fn (array $hour) => CarbonImmutable::parse($hour['time'])->greaterThanOrEqualTo($now->subHour()),
        ));

        return [
            'source' => 'open-meteo',
            'notice' => null,
            'timezone' => (string) ($payload['timezone'] ?? 'Asia/Yangon'),
            'updated_at' => now()->toIso8601String(),
            'current' => [
                'time' => (string) ($current['time'] ?? now()->toIso8601String()),
                'temperature' => $this->round($current['temperature_2m'] ?? null),
                'apparent' => $this->round($current['apparent_temperature'] ?? null),
                'humidity' => (int) ($current['relative_humidity_2m'] ?? 0),
                'wind_speed' => $this->round($current['wind_speed_10m'] ?? null),
                'wind_direction' => (int) ($current['wind_direction_10m'] ?? 0),
                'precipitation' => $this->round($current['precipitation'] ?? null),
                'code' => (int) ($current['weather_code'] ?? 0),
                'condition' => $condition['label'],
                'kind' => $condition['kind'],
            ],
            'hourly' => array_slice($upcoming, 0, 24),
            'daily' => $daily,
        ];
    }

    /**
     * Deterministic sample used only while the upstream service is unreachable.
     *
     * @return array<string, mixed>
     */
    private function sample(float $latitude, float $longitude): array
    {
        $seed = (int) (abs($latitude * 100) + abs($longitude * 100));
        $start = CarbonImmutable::now('Asia/Yangon')->startOfHour();
        $hourly = [];

        for ($index = 0; $index < 24; $index++) {
            $time = $start->addHours($index);
            $swing = sin(($time->hour - 6) / 24 * 2 * M_PI);
            $temperature = 27.5 + $swing * 4.5 + (($seed % 7) / 10);
            $rainChance = (($seed + $time->hour * 7) % 55);
            $hourly[] = [
                'time' => $time->format('Y-m-d\TH:i'),
                'temperature' => round($temperature, 1),
                'precipitation_probability' => $rainChance,
                'precipitation' => $rainChance > 40 ? round($rainChance / 12, 1) : 0.0,
                'code' => $rainChance > 40 ? 61 : 2,
                'condition' => $rainChance > 40 ? 'Light rain' : 'Partly cloudy',
                'kind' => $rainChance > 40 ? 'rain' : 'cloud',
            ];
        }

        $daily = [];
        $today = CarbonImmutable::now('Asia/Yangon')->startOfDay();

        for ($index = 0; $index < 7; $index++) {
            $date = $today->addDays($index);
            $rain = (($seed + $index * 13) % 70) / 10;
            $code = $rain >= 4 ? 63 : ($rain >= 2 ? 2 : 0);
            $meta = self::CONDITIONS[$code];
            $daily[] = [
                'date' => $date->format('Y-m-d'),
                'code' => $code,
                'condition' => $meta['label'],
                'kind' => $meta['kind'],
                'min' => round(23 + (($seed + $index) % 4), 1),
                'max' => round(31 + (($seed + $index) % 5), 1),
                'precipitation_sum' => round($rain, 1),
                'precipitation_probability' => min(95, (int) round($rain * 14)),
                'wind_max' => round(10 + (($seed + $index * 3) % 18), 1),
                'sunrise' => $date->format('Y-m-d').'T06:15',
                'sunset' => $date->format('Y-m-d').'T17:45',
            ];
        }

        $current = $hourly[0];

        return [
            'source' => 'sample',
            'notice' => 'Live weather is unavailable right now. Showing a sample forecast so you can explore the screen.',
            'timezone' => 'Asia/Yangon',
            'updated_at' => now()->toIso8601String(),
            'current' => [
                'time' => $current['time'],
                'temperature' => $current['temperature'],
                'apparent' => round($current['temperature'] + 2.4, 1),
                'humidity' => 72 + ($seed % 12),
                'wind_speed' => 12.5,
                'wind_direction' => 210,
                'precipitation' => 0.0,
                'code' => $current['code'],
                'condition' => $current['condition'],
                'kind' => $current['kind'],
            ],
            'hourly' => $hourly,
            'daily' => $daily,
        ];
    }

    /**
     * Alerts derived purely from the forecast grid: rain, wind, storms, heat,
     * cold and the rainfall side of flooding.
     *
     * @param  list<array<string, mixed>>  $daily
     * @param  list<array<string, mixed>>  $hourly
     * @return list<array<string, mixed>>
     */
    public function forecastAlerts(array $daily, array $hourly): array
    {
        $thresholds = (array) config('weather.thresholds', []);
        $alerts = [];

        $heaviestDay = null;

        foreach ($daily as $day) {
            if ($heaviestDay === null || (float) $day['precipitation_sum'] > (float) $heaviestDay['precipitation_sum']) {
                $heaviestDay = $day;
            }
        }

        $shortRain = array_sum(array_map(
            fn (array $hour) => (float) $hour['precipitation'],
            array_slice($hourly, 0, 12),
        ));

        if ($heaviestDay !== null && (float) $heaviestDay['precipitation_sum'] >= (float) ($thresholds['heavy_rain_mm'] ?? 50)) {
            $alerts[] = HazardAlert::make(
                'heavy-rain',
                HazardCatalog::RAIN,
                HazardAlert::WARNING,
                'Heavy rain expected',
                'မိုးသည်းထန်နိုင်သည်',
                sprintf('%s could bring up to %.0f mm of rain.', $this->dayLabel($heaviestDay['date']), (float) $heaviestDay['precipitation_sum']),
                [
                    'date' => $heaviestDay['date'],
                    'value' => (float) $heaviestDay['precipitation_sum'],
                    'unit' => 'mm',
                    'source' => 'Open-Meteo forecast',
                    'advice' => [
                        'Carry an umbrella and avoid low-lying roads.',
                        'Allow extra travel time and keep documents dry.',
                    ],
                ],
            );
        } elseif ($shortRain >= (float) ($thresholds['short_rain_mm'] ?? 25)) {
            $alerts[] = HazardAlert::make(
                'rain-next-12h',
                HazardCatalog::RAIN,
                HazardAlert::WATCH,
                'Rain in the next 12 hours',
                'နောက် ၁၂ နာရီအတွင်း မိုးရွာနိုင်သည်',
                sprintf('About %.0f mm of rain is forecast in the next 12 hours.', $shortRain),
                [
                    'value' => round($shortRain, 1),
                    'unit' => 'mm',
                    'source' => 'Open-Meteo forecast',
                    'advice' => ['Plan outdoor work around the showers.', 'Keep a rain cover for your phone and bag.'],
                ],
            );
        }

        $windyDay = null;

        foreach ($daily as $day) {
            if ($windyDay === null || (float) $day['wind_max'] > (float) $windyDay['wind_max']) {
                $windyDay = $day;
            }
        }

        if ($windyDay !== null) {
            $wind = (float) $windyDay['wind_max'];
            $cyclone = (float) ($thresholds['cyclone_kmh'] ?? 119);
            $stormWatch = (float) ($thresholds['storm_watch_kmh'] ?? 63);
            $strongWind = (float) ($thresholds['strong_wind_kmh'] ?? 40);

            if ($wind >= $cyclone) {
                $alerts[] = HazardAlert::make(
                    'cyclone-wind',
                    HazardCatalog::CYCLONE,
                    HazardAlert::DANGER,
                    'Cyclone-strength winds expected',
                    'မုန်တိုင်းအဆင့် လေပြင်းတိုက်ခတ်နိုင်သည်',
                    sprintf(
                        'Sustained winds may reach %.0f km/h on %s, which is cyclone strength. Treat roofs, trees and power lines as hazards.',
                        $wind,
                        $this->dayLabel($windyDay['date']),
                    ),
                    [
                        'date' => $windyDay['date'],
                        'value' => $wind,
                        'unit' => 'km/h',
                        'source' => 'Open-Meteo forecast',
                        'advice' => [
                            'Shelter in the sturdiest building available and stay away from windows.',
                            'Fill water containers, charge power banks and plan your evacuation route now.',
                        ],
                    ],
                );
            } elseif ($wind >= $stormWatch) {
                $alerts[] = HazardAlert::make(
                    'severe-gale',
                    HazardCatalog::WIND,
                    HazardAlert::WARNING,
                    'Severe gales expected',
                    'လေအလွန်ပြင်းထန်နိုင်သည်',
                    sprintf(
                        'Winds may reach %.0f km/h on %s. Small boats and ferries should stay in port.',
                        $wind,
                        $this->dayLabel($windyDay['date']),
                    ),
                    [
                        'date' => $windyDay['date'],
                        'value' => $wind,
                        'unit' => 'km/h',
                        'source' => 'Open-Meteo forecast',
                        'advice' => [
                            'Secure loose roofing, signage and anything that can become a projectile.',
                            'Postpone boat trips, and avoid trees, poles and billboards on land.',
                        ],
                    ],
                );
            } elseif ($wind >= $strongWind) {
                $alerts[] = HazardAlert::make(
                    'strong-wind',
                    HazardCatalog::WIND,
                    HazardAlert::WATCH,
                    'Strong winds',
                    'လေပြင်းတိုက်ခတ်နိုင်သည်',
                    sprintf('Winds may reach %.0f km/h on %s.', $wind, $this->dayLabel($windyDay['date'])),
                    [
                        'date' => $windyDay['date'],
                        'value' => $wind,
                        'unit' => 'km/h',
                        'source' => 'Open-Meteo forecast',
                        'advice' => [
                            'Secure loose roofs, signs and outdoor furniture.',
                            'Avoid sheltering under trees or weak structures.',
                        ],
                    ],
                );
            }
        }

        $stormChance = 0;

        foreach (array_slice($hourly, 0, 24) as $hour) {
            if (($hour['kind'] ?? '') === 'storm') {
                $stormChance = max($stormChance, (int) ($hour['precipitation_probability'] ?? 0));
            }
        }

        if ($stormChance >= (int) ($thresholds['thunderstorm_probability'] ?? 70)) {
            $alerts[] = HazardAlert::make(
                'thunderstorm',
                HazardCatalog::STORM,
                HazardAlert::WARNING,
                'Thunderstorms likely today',
                'လျှပ်ပြက်မိုး သည်းထန်စွာ ရွာနိုင်သည်',
                sprintf(
                    'There is a %d%% chance of thunderstorms in the next 24 hours, with short heavy downpours and lightning.',
                    $stormChance,
                ),
                [
                    'value' => (float) $stormChance,
                    'unit' => '%',
                    'source' => 'Open-Meteo forecast',
                    'advice' => [
                        'When you hear thunder, get inside a solid building — open sheds are not safe.',
                        'Unplug appliances and stay off flooded roads where cables may have fallen.',
                    ],
                ],
            );
        }

        $threeDayRain = array_sum(array_map(
            fn (array $day) => (float) $day['precipitation_sum'],
            array_slice($daily, 0, 3),
        ));

        if ($threeDayRain >= (float) ($thresholds['flood_3day_mm'] ?? 100)) {
            $alerts[] = HazardAlert::make(
                'flood-risk',
                HazardCatalog::FLOOD,
                HazardAlert::DANGER,
                'Flood risk this week',
                'ရေကြီးနိုင်သည့် အန္တရာယ်ရှိသည်',
                sprintf('%.0f mm of rain is forecast over the next three days. Low-lying areas may flood.', $threeDayRain),
                [
                    'value' => round($threeDayRain, 1),
                    'unit' => 'mm',
                    'source' => 'Open-Meteo forecast',
                    'advice' => [
                        'Move valuables and important documents to higher ground.',
                        'Avoid driving through flooded roads and follow local advice.',
                    ],
                ],
            );
        }

        $hottestDay = null;
        $coldestDay = null;

        foreach ($daily as $day) {
            if ($hottestDay === null || (float) $day['max'] > (float) $hottestDay['max']) {
                $hottestDay = $day;
            }

            if ($coldestDay === null || (float) $day['min'] < (float) $coldestDay['min']) {
                $coldestDay = $day;
            }
        }

        if ($hottestDay !== null && (float) $hottestDay['max'] >= (float) ($thresholds['heat_c'] ?? 38)) {
            $heat = (float) $hottestDay['max'];

            $alerts[] = HazardAlert::make(
                'heat',
                HazardCatalog::HEAT,
                $heat >= (float) ($thresholds['heat_c'] ?? 38) + 5 ? HazardAlert::WARNING : HazardAlert::WATCH,
                'Very hot day',
                'အပူရှိန်မြင့်နိုင်သည်',
                sprintf('Temperatures may reach %.0f°C on %s.', $heat, $this->dayLabel($hottestDay['date'])),
                [
                    'date' => $hottestDay['date'],
                    'value' => $heat,
                    'unit' => '°C',
                    'source' => 'Open-Meteo forecast',
                    'advice' => [
                        'Drink water often and limit midday outdoor activity.',
                        'Never leave children or pets in a parked vehicle.',
                    ],
                ],
            );
        }

        if ($coldestDay !== null && (float) $coldestDay['min'] <= (float) ($thresholds['cold_c'] ?? 12)) {
            $cold = (float) $coldestDay['min'];

            $alerts[] = HazardAlert::make(
                'cold-snap',
                HazardCatalog::COLD,
                HazardAlert::WATCH,
                'Very cold mornings',
                'နံနက်ခင်း အလွန်အေးခဲနိုင်သည်',
                sprintf('Temperatures may drop to %.0f°C on %s, coldest in the early hours.', $cold, $this->dayLabel($coldestDay['date'])),
                [
                    'date' => $coldestDay['date'],
                    'value' => $cold,
                    'unit' => '°C',
                    'source' => 'Open-Meteo forecast',
                    'advice' => [
                        'Keep warm layers for early travel, especially on hill routes.',
                        'Watch children, elders and anyone sleeping without a roof overhead.',
                    ],
                ],
            );
        }

        return $alerts;
    }

    private function dayLabel(string $date): string
    {
        return CarbonImmutable::parse($date)->format('D, j M');
    }

    /**
     * @return array<string, mixed>
     */
    private function location(float $latitude, float $longitude, ?array $location): array
    {
        $nearest = $location;

        if ($nearest === null) {
            $nearest = collect($this->cities())
                ->sortBy(fn (array $city) => $this->geo->distanceKm(
                    $latitude,
                    $longitude,
                    (float) $city['latitude'],
                    (float) $city['longitude'],
                ))
                ->first();
        }

        return [
            'key' => $nearest['key'] ?? null,
            'name' => $nearest['name'] ?? 'Current location',
            'myanmar' => $nearest['myanmar'] ?? '',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'timezone' => 'Asia/Yangon',
        ];
    }

    private function round(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 1);
    }
}
