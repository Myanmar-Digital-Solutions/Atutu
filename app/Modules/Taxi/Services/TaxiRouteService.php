<?php

namespace App\Modules\Taxi\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Road geometry for the ride map.
 *
 * Geometry comes from a configurable OSRM-compatible router and is cached.
 * Pickup and dropoff pins are snapped to the nearest drivable road (OSRM
 * waypoints) so the drawn line starts and ends on the street network, with
 * the walking offset reported back to the client. Distance and duration still
 * use TaxiPricingService so the line on the map agrees with the quoted fare;
 * a time-of-day traffic estimate then adjusts the displayed ETA.
 */
class TaxiRouteService
{
    private const TRAFFIC_LABELS = [
        'light' => 'Light traffic',
        'moderate' => 'Moderate traffic',
        'heavy' => 'Heavy traffic',
    ];

    public function __construct(private readonly TaxiPricingService $pricing) {}

    /**
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return array{
     *     distance_km: float,
     *     duration_minutes: int,
     *     base_duration_minutes: int,
     *     geometry: list<array{0: float, 1: float}>,
     *     source: string,
     *     pickup: array{latitude: float, longitude: float, snapped: bool, offset_m: float, road: string|null}|null,
     *     dropoff: array{latitude: float, longitude: float, snapped: bool, offset_m: float, road: string|null}|null,
     *     traffic: array{level: string, label: string, multiplier: float, delay_minutes: int, window: string|null, estimated: bool, updated_at: string}|null,
     *     provider: array{distance_km: float, duration_minutes: int}|null
     * }
     */
    public function route(array $points): array
    {
        $points = array_values(array_filter(
            $points,
            fn (array $point) => isset($point['latitude'], $point['longitude']),
        ));

        if (count($points) < 2) {
            return [
                'distance_km' => 0.0,
                'duration_minutes' => 0,
                'base_duration_minutes' => 0,
                'geometry' => [],
                'source' => 'none',
                'pickup' => null,
                'dropoff' => null,
                'traffic' => null,
                'provider' => null,
            ];
        }

        $distance = 0.0;
        $minutes = 0;

        for ($i = 1; $i < count($points); $i++) {
            $leg = $this->pricing->roadDistanceKm(
                (float) $points[$i - 1]['latitude'],
                (float) $points[$i - 1]['longitude'],
                (float) $points[$i]['latitude'],
                (float) $points[$i]['longitude'],
            );
            $distance += $leg;
            $minutes += $this->pricing->durationMinutes($leg);
        }

        $baseMinutes = max(1, $minutes);
        $provider = $this->providerRoute($points);
        $traffic = $this->trafficEstimate($baseMinutes);
        $duration = $traffic === null
            ? $baseMinutes
            : max(1, (int) ceil($baseMinutes * $traffic['multiplier']));

        $waypoints = $provider['waypoints'] ?? [];

        return [
            'distance_km' => round(max(0.1, $distance), 2),
            'duration_minutes' => $duration,
            'base_duration_minutes' => $baseMinutes,
            'geometry' => $provider['geometry'] ?? $this->fallbackGeometry($points),
            'source' => $provider === null ? 'fallback' : 'osrm',
            'pickup' => $waypoints[0] ?? $this->plainWaypoint($points[0]),
            'dropoff' => $waypoints[count($points) - 1] ?? $this->plainWaypoint($points[count($points) - 1]),
            'traffic' => $traffic,
            'provider' => $provider === null ? null : [
                'distance_km' => $provider['distance_km'],
                'duration_minutes' => $provider['duration_minutes'],
            ],
        ];
    }

    /**
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return array{
     *     geometry: list<array{0: float, 1: float}>,
     *     distance_km: float,
     *     duration_minutes: int,
     *     waypoints: list<array{latitude: float, longitude: float, snapped: bool, offset_m: float, road: string|null}>
     * }|null
     */
    private function providerRoute(array $points): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $cacheKey = 'taxi:route:v2:'.sha1(json_encode(array_map(
            fn (array $point) => [round((float) $point['latitude'], 5), round((float) $point['longitude'], 5)],
            $points,
        )));

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $coordinates = implode(';', array_map(
            fn (array $point) => sprintf('%.5F,%.5F', $point['longitude'], $point['latitude']),
            $points,
        ));

        $profile = rawurlencode((string) config('atutu.taxi.map.routing.profile', 'driving'));
        $query = [
            'overview' => 'full',
            'geometries' => 'geojson',
            'steps' => 'false',
            // Alternatives let us keep the quickest road option instead
            // of blindly accepting the router's first suggestion.
            'alternatives' => 'true',
            'annotations' => 'false',
        ];

        foreach ($this->routerUrls() as $baseUrl) {
            $route = $this->fetchRoute($baseUrl, $profile, $coordinates, $query);

            if ($route === null) {
                continue;
            }

            $result = [
                'geometry' => $route['geometry'],
                'distance_km' => $route['distance_km'],
                'duration_minutes' => $route['duration_minutes'],
                'waypoints' => $this->mapWaypoints($route['waypoints'], $points),
            ];

            Cache::put(
                $cacheKey,
                $result,
                max(60, (int) config('atutu.taxi.map.routing.cache_seconds', 86400)),
            );

            return $result;
        }

        return null;
    }

    /**
     * Ask one router for road geometry. Callers try the providers in order so
     * a slow or overloaded public router does not force a straight-line map.
     *
     * @param  array<string, string>  $query
     * @return array{
     *     geometry: list<array{0: float, 1: float}>,
     *     distance_km: float,
     *     duration_minutes: int,
     *     waypoints: array<int, array<string, mixed>>
     * }|null
     */
    private function fetchRoute(string $baseUrl, string $profile, string $coordinates, array $query): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => $this->userAgent()])
                // Laravel pins TLS 1.2 by default; some routers only accept a
                // higher negotiated version, so let cURL choose (certificates
                // are still verified).
                ->withOptions([
                    'crypto_method' => null,
                    'connect_timeout' => max(1, (int) config('atutu.taxi.map.routing.connect_timeout_seconds', 4)),
                ])
                ->timeout(max(2, (int) config('atutu.taxi.map.routing.timeout_seconds', 6)))
                ->acceptJson()
                ->get("{$baseUrl}/route/v1/{$profile}/{$coordinates}", $query);

            if (! $response->ok()) {
                Log::debug('Taxi route provider rejected the request.', [
                    'provider' => $baseUrl,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $payload = $response->json();
            $route = is_array($payload) && ($payload['code'] ?? null) === 'Ok'
                ? $this->bestRoute((array) ($payload['routes'] ?? []))
                : null;

            if (! is_array($route) || ! isset($route['geometry']['coordinates']) || ! is_array($route['geometry']['coordinates'])) {
                return null;
            }

            $geometry = [];

            foreach ($route['geometry']['coordinates'] as $pair) {
                if (! is_array($pair) || count($pair) < 2) {
                    continue;
                }

                $geometry[] = [round((float) $pair[1], 6), round((float) $pair[0], 6)];
            }

            if (count($geometry) < 2) {
                return null;
            }

            return [
                'geometry' => $this->thin($geometry),
                'distance_km' => round(((float) ($route['distance'] ?? 0)) / 1000, 2),
                'duration_minutes' => max(1, (int) ceil(((float) ($route['duration'] ?? 0)) / 60)),
                'waypoints' => (array) ($payload['waypoints'] ?? []),
            ];
        } catch (\Throwable $exception) {
            Log::debug('Taxi route provider failed.', [
                'provider' => $baseUrl,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function routerUrls(): array
    {
        $configured = [
            config('atutu.taxi.map.routing.base_url'),
            ...(array) config('atutu.taxi.map.routing.fallback_urls', []),
        ];

        $urls = array_map(
            fn ($url) => rtrim(trim((string) $url), '/'),
            array_filter($configured, fn ($url) => is_string($url) && trim($url) !== ''),
        );

        return array_values(array_unique($urls));
    }

    /**
     * Pick the quickest route, breaking ties on the shortest distance.
     *
     * @param  list<array<string, mixed>>  $routes
     * @return array<string, mixed>|null
     */
    private function bestRoute(array $routes): ?array
    {
        $best = null;

        foreach ($routes as $candidate) {
            if (! is_array($candidate) || ! isset($candidate['geometry']['coordinates'])) {
                continue;
            }

            if ($best === null) {
                $best = $candidate;

                continue;
            }

            $candidateMinutes = (float) ($candidate['duration'] ?? INF);
            $bestMinutes = (float) ($best['duration'] ?? INF);

            if ($candidateMinutes < $bestMinutes
                || ($candidateMinutes === $bestMinutes
                    && (float) ($candidate['distance'] ?? INF) < (float) ($best['distance'] ?? INF))) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * OSRM answers with the snapped position for every requested coordinate.
     * A pin dropped inside a block is moved onto the nearest drivable road and
     * the offset is reported so the client can draw the short walk.
     *
     * @param  list<array<string, mixed>>  $raw
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return list<array{latitude: float, longitude: float, snapped: bool, offset_m: float, road: string|null}>
     */
    private function mapWaypoints(array $raw, array $points): array
    {
        $waypoints = [];

        foreach (array_values($points) as $index => $point) {
            $latitude = (float) $point['latitude'];
            $longitude = (float) $point['longitude'];
            $source = $raw[$index] ?? null;
            $location = is_array($source) && is_array($source['location'] ?? null) ? $source['location'] : null;

            if (! is_array($location) || count($location) < 2) {
                $waypoints[] = $this->plainWaypoint($point);

                continue;
            }

            $snappedLat = (float) $location[1];
            $snappedLng = (float) $location[0];
            $offset = isset($source['distance'])
                ? (float) $source['distance']
                : $this->pricing->distanceKm($latitude, $longitude, $snappedLat, $snappedLng) * 1000;

            $waypoints[] = [
                'latitude' => round($snappedLat, 6),
                'longitude' => round($snappedLng, 6),
                'snapped' => $offset >= 1.0,
                'offset_m' => round(max(0.0, $offset), 1),
                'road' => isset($source['name']) && is_string($source['name']) && $source['name'] !== ''
                    ? $source['name']
                    : null,
            ];
        }

        return $waypoints;
    }

    /**
     * @param  array{latitude: float, longitude: float}  $point
     * @return array{latitude: float, longitude: float, snapped: bool, offset_m: float, road: string|null}
     */
    private function plainWaypoint(array $point): array
    {
        return [
            'latitude' => (float) $point['latitude'],
            'longitude' => (float) $point['longitude'],
            'snapped' => false,
            'offset_m' => 0.0,
            'road' => null,
        ];
    }

    /**
     * Time-of-day traffic estimate. This is a model, not live probe data:
     * weekday rush windows come from config and weekends flow better.
     *
     * @return array{level: string, label: string, multiplier: float, delay_minutes: int, window: string|null, estimated: bool, updated_at: string}|null
     */
    private function trafficEstimate(int $baseMinutes): ?array
    {
        $config = (array) config('atutu.taxi.map.routing.traffic', []);

        if (! (bool) ($config['enabled'] ?? true)) {
            return null;
        }

        try {
            $now = CarbonImmutable::now((string) ($config['timezone'] ?? 'Asia/Yangon'));
        } catch (\Throwable) {
            $now = CarbonImmutable::now();
        }

        $multiplier = 1.0;
        $window = null;

        foreach ((array) ($config['windows'] ?? []) as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            if (! $this->withinWindow(
                $now,
                (string) ($candidate['starts_at'] ?? ''),
                (string) ($candidate['ends_at'] ?? ''),
            )) {
                continue;
            }

            $windowMultiplier = (float) ($candidate['multiplier'] ?? 1.0);

            if ($windowMultiplier > $multiplier) {
                $multiplier = $windowMultiplier;
                $window = (string) ($candidate['label'] ?? $candidate['key'] ?? 'Peak');
            }
        }

        if ($now->isoWeekday() >= 6) {
            $multiplier *= max(0.5, (float) ($config['weekend_multiplier'] ?? 0.95));
            $window = $window ?? 'Weekend';
        }

        $multiplier = round(max(0.5, min(3.0, $multiplier)), 2);
        $heavyThreshold = max(1.0, (float) ($config['heavy_threshold'] ?? 1.3));
        $moderateThreshold = max(1.0, (float) ($config['moderate_threshold'] ?? 1.1));

        $level = match (true) {
            $multiplier >= $heavyThreshold => 'heavy',
            $multiplier >= $moderateThreshold => 'moderate',
            default => 'light',
        };

        return [
            'level' => $level,
            'label' => self::TRAFFIC_LABELS[$level],
            'multiplier' => $multiplier,
            'delay_minutes' => max(0, (int) ceil($baseMinutes * ($multiplier - 1))),
            'window' => $window,
            'estimated' => true,
            'updated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ];
    }

    private function withinWindow(CarbonInterface $now, string $startsAt, string $endsAt): bool
    {
        $start = $this->minutesOfDay($startsAt);
        $end = $this->minutesOfDay($endsAt);

        if ($start === null || $end === null || $start === $end) {
            return false;
        }

        $current = $now->hour * 60 + $now->minute;

        return $start < $end
            ? $current >= $start && $current < $end
            : $current >= $start || $current < $end;
    }

    private function minutesOfDay(string $time): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];

        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return $hours * 60 + $minutes;
    }

    /**
     * Keep payloads small on long inter-city trips. OSRM returns a vertex per
     * road segment; the map only needs a smooth line.
     *
     * @param  list<array{0: float, 1: float}>  $geometry
     * @return list<array{0: float, 1: float}>
     */
    private function thin(array $geometry): array
    {
        $max = max(50, (int) config('atutu.taxi.map.routing.max_geometry_points', 600));

        if (count($geometry) <= $max) {
            return $geometry;
        }

        $step = (count($geometry) - 1) / ($max - 1);
        $thinned = [];

        for ($i = 0; $i < $max; $i++) {
            $thinned[] = $geometry[(int) round($i * $step)];
        }

        $thinned[count($thinned) - 1] = $geometry[count($geometry) - 1];

        return $thinned;
    }

    /**
     * A gentle curve between the waypoints keeps the offline line legible
     * without pretending to know the street network.
     *
     * @param  list<array{latitude: float, longitude: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private function fallbackGeometry(array $points): array
    {
        $geometry = [];

        for ($i = 1; $i < count($points); $i++) {
            $fromLat = (float) $points[$i - 1]['latitude'];
            $fromLng = (float) $points[$i - 1]['longitude'];
            $toLat = (float) $points[$i]['latitude'];
            $toLng = (float) $points[$i]['longitude'];

            $km = $this->pricing->distanceKm($fromLat, $fromLng, $toLat, $toLng);
            $steps = (int) min(120, max(2, ceil($km / 0.15)));

            $deltaLat = $toLat - $fromLat;
            $deltaLng = $toLng - $fromLng;
            $length = sqrt($deltaLat ** 2 + $deltaLng ** 2) ?: 1.0;
            $perpLat = -$deltaLng / $length;
            $perpLng = $deltaLat / $length;
            $curve = min(0.004, $km / 200000);

            for ($step = $i === 1 ? 0 : 1; $step <= $steps; $step++) {
                $t = $step / $steps;
                $bend = sin(M_PI * $t) * $curve;

                $geometry[] = [
                    round($fromLat + $deltaLat * $t + $perpLat * $bend, 6),
                    round($fromLng + $deltaLng * $t + $perpLng * $bend, 6),
                ];
            }
        }

        return $geometry;
    }

    private function enabled(): bool
    {
        return (bool) config('atutu.taxi.map.routing.enabled', true);
    }

    private function userAgent(): string
    {
        $configured = trim((string) config('atutu.taxi.map.geocoding.user_agent', ''));

        return $configured !== ''
            ? $configured
            : config('app.name', 'Atutu').' Taxi ('.config('app.url', 'http://localhost').')';
    }
}
