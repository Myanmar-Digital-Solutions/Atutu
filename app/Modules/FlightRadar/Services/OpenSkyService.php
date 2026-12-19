<?php

namespace App\Modules\FlightRadar\Services;

use App\Modules\Shared\Support\Basemap;
use App\Modules\Shared\Support\GeoService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Aircraft positions for the Flight Radar mini app.
 *
 * OpenSky is a research feed with a small daily credit quota, so this service
 * never lets a client drive the upstream call: one snapshot per area is cached
 * and shared, and once the day's call budget is spent the last good snapshot is
 * served back with a staleness notice instead of another upstream request.
 */
final class OpenSkyService
{
    private const CACHE_PREFIX = 'flight-radar:v1';

    /** Squawks that turn a glyph red: unlawful interference, radio failure, emergency. */
    private const EMERGENCY_SQUAWKS = ['7500', '7600', '7700'];

    public function __construct(private readonly GeoService $geo) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function zones(): array
    {
        $zones = [];

        foreach ($this->config('zones', []) as $zone) {
            $zones[$zone['key']] = $zone;
        }

        return $zones;
    }

    public function isConfigured(): bool
    {
        return filled($this->config('username')) && filled($this->config('password'));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function snapshot(array $query = []): array
    {
        $bounds = $this->bounds($query);
        $cacheKey = $this->snapshotKey($bounds);

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $budget = $this->budget();

        if ($budget['spent']) {
            return $this->degraded($bounds, $budget, 'The daily lookup allowance for live aircraft positions is used up.');
        }

        try {
            // Counted up front: a call that fails still spent the credit.
            $this->recordCall();
            $snapshot = $this->fetch($bounds);
            $snapshot['budget'] = $this->budget();
        } catch (ConnectionException|RuntimeException $exception) {
            report($exception);

            return $this->degraded(
                $bounds,
                $this->budget(),
                $this->config('attribution.notice', ''),
                'The live aircraft feed is temporarily unavailable.',
            );
        }

        $this->cache($cacheKey, $bounds, $snapshot);

        return $snapshot;
    }

    /**
     * The newest snapshot already in cache, if any. Callers that only want to
     * summarise activity (the launcher tile) must not spend a lookup credit, so
     * this never talks to OpenSky.
     *
     * @param  array{zone?: string|null}  $query
     * @return array{count: int, airborne: int, source: string, observed_at_unix: int}|null
     */
    public function cachedSummary(array $query = []): ?array
    {
        $snapshot = Cache::get($this->snapshotKey($this->bounds($query)));

        if (! is_array($snapshot) || ! isset($snapshot['summary'])) {
            return null;
        }

        $summary = (array) $snapshot['summary'];

        return [
            'count' => (int) ($summary['count'] ?? 0),
            'airborne' => (int) ($summary['airborne'] ?? 0),
            'source' => (string) ($snapshot['source'] ?? 'unknown'),
            'observed_at_unix' => (int) ($snapshot['observed_at_unix'] ?? 0),
        ];
    }

    /**
     * The catalogue a client needs before it can plot anything: areas, fields,
     * attribution and how much of today's allowance is left.
     *
     * @return array<string, mixed>
     */
    public function meta(?string $zoneKey = null): array
    {
        $zones = $this->zones();
        $zone = $zones[$zoneKey ?? ''] ?? $zones[$this->config('default_zone', 'yangon')] ?? null;

        return [
            'source' => 'opensky',
            'attribution' => $this->config('attribution', []),
            'live' => $this->isConfigured(),
            'snapshot_ttl' => $this->int('snapshot_ttl', 120),
            'refresh_seconds' => $this->int('refresh_seconds', 60),
            'default_zone' => $zone['key'] ?? null,
            'zones' => array_values($zones),
            'airports' => $this->config('airports', []),
            'map' => $this->mapMeta(),
            'glyph' => $this->config('glyph', []),
            'trail' => [
                'depth' => $this->int('trail.depth', 12),
                'seconds' => $this->int('trail.ttl', 900),
            ],
            'limits' => [
                'max_aircraft' => $this->int('max_aircraft', 250),
                'max_radius_km' => $this->int('max_radius_km', 200),
            ],
            'budget' => $this->budget(),
        ];
    }

    /**
     * Basemap layers a client can draw without a key. Every layer is
     * OpenStreetMap; a layer may carry a label overlay of its own.
     *
     * @return array<string, mixed>
     */
    private function mapMeta(): array
    {
        $map = $this->config('map', []);

        /*
         * The radar's one basemap follows Admin > Maps so the aircraft view and
         * the taxi view are drawn from the same tiles; the overlay layers keep
         * their own endpoints because they carry different data, not a street
         * basemap.
         */
        $basemap = Basemap::primary();

        $layers = array_values(array_map(
            static fn (array $layer): array => [
                'key' => $layer['key'],
                'name' => $layer['name'] ?? $layer['key'],
                'url' => ($layer['overlay'] ?? null) === null && $basemap !== null
                    ? $basemap['url']
                    : $layer['url'],
                'attribution' => ($layer['overlay'] ?? null) === null && $basemap !== null
                    ? $basemap['attribution']
                    : ($layer['attribution'] ?? ''),
                'max_zoom' => $layer['max_zoom'] ?? 17,
                'overlay' => $layer['overlay'] ?? null,
            ],
            $map['layers'] ?? [],
        ));

        return [
            'min_zoom' => $map['min_zoom'] ?? 4,
            'max_zoom' => $map['max_zoom'] ?? 17,
            'center' => $map['default_center'] ?? null,
            'zoom' => $map['default_zoom'] ?? 6,
            'layers' => array_values($layers),
        ];
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array{used: int, budget: int, spent: bool, retry_after_seconds: int|null}
     */
    public function budget(): array
    {
        $budget = max(1, $this->int('daily_call_budget', 360));
        $used = (int) Cache::get($this->budgetKey(), 0);

        return [
            'used' => $used,
            'budget' => $budget,
            'spent' => $used >= $budget,
            'resets_at' => now('UTC')->endOfDay()->toIso8601String(),
        ];
    }

    /**
     * @return array{south: float, west: float, north: float, east: float}
     */
    private function bounds(array $query): array
    {
        $zones = $this->zones();

        // An explicit position wins over both the zone and the default.
        if (isset($query['latitude'], $query['longitude'])) {
            // One credit per call only holds while the box stays under 25 square degrees.
            $radius = min((float) ($query['radius_km'] ?? $this->int('default_radius_km', 150)), (float) $this->int('max_radius_km', 200));
            $box = $this->geo->boundingBox((float) $query['latitude'], (float) $query['longitude'], $radius);

            return [
                'south' => $box['min_lat'],
                'west' => $box['min_lng'],
                'north' => $box['max_lat'],
                'east' => $box['max_lng'],
            ];
        }

        $zoneKey = $query['zone'] ?? $this->config('default_zone', 'yangon');
        $fallback = $zones[$this->config('default_zone', 'yangon')]['bbox'] ?? [
            'south' => 15.5, 'west' => 95.5, 'north' => 18.5, 'east' => 97.5,
        ];

        return is_string($zoneKey) && isset($zones[$zoneKey]) ? $zones[$zoneKey]['bbox'] : $fallback;
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array<string, mixed>
     */
    private function fetch(array $bounds): array
    {
        $response = Http::timeout(max(2, $this->int('timeout', 8)))
            ->retry(1, 250, throw: false)
            ->accept('application/json')
            ->withHeaders($this->headers())
            ->withOptions(['query' => [
                'lamin' => round($bounds['south'], 4),
                'lamax' => round($bounds['north'], 4),
                'lomin' => round($bounds['west'], 4),
                'lomax' => round($bounds['east'], 4),
            ]])
            ->get((string) $this->config('endpoint'));

        if ($response->status() === 429) {
            throw new RuntimeException($this->throttledMessage($response));
        }

        if ($response->failed()) {
            throw new RuntimeException('Aircraft feed returned '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload) || ! array_key_exists('states', $payload)) {
            throw new RuntimeException('Aircraft feed returned an unexpected payload.');
        }

        return $this->normalise($bounds, $payload, (int) ($payload['time'] ?? now()->getTimestamp()));
    }

    /**
     * OpenSky answers a positional array per aircraft rather than an object, so
     * every field is read by index and re-labelled for the client.
     *
     * @param  array<int, mixed>  $states
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array<string, mixed>
     */
    private function normalise(array $bounds, array $payload, int $observedAt): array
    {
        $limit = $this->int('max_aircraft', 250);
        $aircraft = [];

        foreach ($payload['states'] ?? [] as $state) {
            if (! is_array($state) || count($state) < 11) {
                continue;
            }

            $latitude = $state[6] ?? null;
            $longitude = $state[5] ?? null;

            // Ground broadcasts still fall inside the box but carry no position.
            if (! is_numeric($latitude) || ! is_numeric($longitude)) {
                continue;
            }

            $aircraft[] = $this->track([
                'icao24' => $state[0] ?? null,
                'callsign' => $this->callsign($state[1] ?? null),
                'country' => $state[2] ?? null,
                'latitude' => (float) $latitude,
                'longitude' => (float) $longitude,
                'altitude_m' => is_numeric($state[7] ?? null) ? (float) $state[7] : null,
                'on_ground' => (bool) ($state[8] ?? true),
                'velocity_ms' => is_numeric($state[9] ?? null) ? (float) $state[9] : null,
                'true_track' => is_numeric($state[10] ?? null) ? (float) $state[10] : null,
                'vertical_rate_ms' => is_numeric($state[11] ?? null) ? (float) $state[11] : null,
                'squawk' => isset($state[14]) && is_string($state[14]) ? $state[14] : null,
                'position_time' => is_numeric($state[3] ?? null) ? (int) $state[3] : null,
                'last_contact' => is_numeric($state[4] ?? null) ? (int) $state[4] : null,
                'source' => isset($state[16]) && is_string($state[16]) ? $state[16] : 'unknown',
            ]);

            if (count($aircraft) >= $limit) {
                break;
            }
        }

        return $this->withTrails(
            $this->package($bounds, $aircraft, 'live', $observedAt, null),
            $aircraft,
            $observedAt,
        );
    }

    /**
     * Rolls the positions we have already received into a short history per
     * aircraft. Building it here costs no extra lookup, which is the whole
     * point: OpenSky charges per bounding-box poll, not per client.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $aircraft
     * @return array<string, mixed>
     */
    private function withTrails(array $snapshot, array $aircraft, int $observedAt): array
    {
        $depth = $this->int('trail.depth', 12);
        $window = max(60, $this->int('trail.ttl', 900));
        $trails = [];

        foreach (array_slice($aircraft, 0, $this->int('trail.max_tracks', 80)) as $track) {
            $icao24 = strtolower((string) $track['icao24']);

            if ($icao24 === '') {
                continue;
            }

            $key = self::CACHE_PREFIX.':trail:'.$icao24;
            $point = [
                round($track['latitude'], 4),
                round($track['longitude'], 4),
                $track['altitude_ft'],
                (int) ($track['position_time'] ?: $observedAt),
            ];

            $points = array_values(array_filter(
                (array) Cache::get($key, []),
                static fn (array $stored): bool => count($stored) === 4
                    && $stored[3] >= $observedAt - $window,
            ));

            // OpenSky keeps reporting the same fix between polls.
            if (! $this->isFreshPoint($points, $point)) {
                if ($points !== []) {
                    $trails[$icao24] = $points;
                }

                continue;
            }

            $points[] = $point;
            $points = array_slice($points, -$depth);

            Cache::put($key, $points, $window);
            $trails[$icao24] = $points;
        }

        $snapshot['trails'] = $trails;

        return $snapshot;
    }

    /**
     * @param  list<array<int, mixed>>  $points
     * @param  array{0: float, 1: float, 2: int|null, 3: int}  $point
     */
    private function isFreshPoint(array $points, array $point): bool
    {
        $last = $points === [] ? null : $points[array_key_last($points)];

        return $last === null || $last[0] !== $point[0] || $last[1] !== $point[1] || $last[3] !== $point[3];
    }

    /**
     * @param  array<string, mixed>  $track
     * @return array<string, mixed>
     */
    private function track(array $track): array
    {
        $nearest = $this->nearestField($track['latitude'], $track['longitude']);

        // Phases read the converted units, so they are computed before them.
        $derived = [
            ...$track,
            'altitude_ft' => $track['altitude_m'] === null ? null : (int) round($track['altitude_m'] * 3.28084),
            'speed_kmh' => $track['velocity_ms'] === null ? null : (int) round($track['velocity_ms'] * 3.6),
            'speed_knots' => $track['velocity_ms'] === null ? null : (int) round($track['velocity_ms'] * 1.94384),
            'climb_fpm' => $track['vertical_rate_ms'] === null ? null : (int) round($track['vertical_rate_ms'] * 196.85),
            'nearest_field' => $nearest,
        ];

        return [
            ...$derived,
            'phase' => $this->phase($derived),
            'flight_phase' => $this->flightPhase($derived, $nearest),
        ];
    }

    /**
     * Glyph state, in the order radar apps colour them: an emergency squawk
     * outranks everything, then the ground flag.
     *
     * @param  array<string, mixed>  $track
     */
    private function phase(array $track): string
    {
        if (in_array((string) ($track['squawk'] ?? ''), self::EMERGENCY_SQUAWKS, true)) {
            return 'emergency';
        }

        return $track['on_ground'] ? 'ground' : 'airborne';
    }

    /**
     * A plain-language read of where the flight is in its job, from altitude,
     * vertical rate and how close the nearest field is. Heuristics only — the
     * feed does not carry a filed plan.
     *
     * @param  array<string, mixed>  $track
     * @param  array{icao: string, iata: string|null, name: string, distance_km: int}|null  $nearest
     */
    private function flightPhase(array $track, ?array $nearest): string
    {
        if ($track['on_ground']) {
            return ($track['speed_kmh'] ?? 0) < 40 ? 'Taxiing' : 'Take-off or landing roll';
        }

        $nearField = $nearest !== null && $nearest['distance_km'] <= 45;
        $low = $track['altitude_m'] !== null && $track['altitude_m'] <= 915;

        if ($nearField && $low) {
            return ($track['climb_fpm'] ?? 0) > 100 ? 'Departure' : 'Arrival';
        }

        if (($track['climb_fpm'] ?? 0) > 100) {
            return 'Climbing';
        }

        if (($track['climb_fpm'] ?? 0) < -100) {
            return 'Descending';
        }

        return 'Cruise';
    }

    /**
     * @return array{icao: string, iata: string|null, name: string, distance_km: int}|null
     */
    private function nearestField(float $latitude, float $longitude): ?array
    {
        $best = null;
        $bestKm = null;

        foreach ($this->config('airports', []) as $airport) {
            $km = $this->geo->distanceKm(
                $latitude,
                $longitude,
                (float) $airport['latitude'],
                (float) $airport['longitude'],
            );

            if ($bestKm === null || $km < $bestKm) {
                $bestKm = $km;
                $best = $airport;
            }
        }

        if ($best === null) {
            return null;
        }

        return [
            'icao' => $best['icao'],
            'iata' => ($best['iata'] ?? '') !== '' ? $best['iata'] : null,
            'name' => $best['name'],
            'distance_km' => (int) round($bestKm),
        ];
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @param  list<array<string, mixed>>  $aircraft
     * @return array<string, mixed>
     */
    private function package(array $bounds, array $aircraft, string $source, int $observedAt, ?string $notice): array
    {
        $zone = $this->zoneFor($bounds);
        $airborne = array_filter($aircraft, static fn (array $track): bool => ! $track['on_ground']);

        return [
            'source' => $source,
            'observed_at' => gmdate('c', $observedAt),
            'observed_at_unix' => $observedAt,
            'generated_at' => now()->toIso8601String(),
            'age_seconds' => max(0, now()->getTimestamp() - $observedAt),
            'zone' => $zone === null ? null : array_diff_key($zone, ['bbox' => null]),
            'bounds' => $bounds,
            'notice' => $notice,
            'attribution' => $this->config('attribution', []),
            'summary' => [
                'count' => count($aircraft),
                'airborne' => count($airborne),
                'callsigns' => count(array_filter(array_column($aircraft, 'callsign'))),
                'countries' => count(array_unique(array_filter(array_column($aircraft, 'country')))),
            ],
            'aircraft' => $aircraft,
            'trails' => [],
            'budget' => $this->budget(),
        ];
    }

    /**
     * Deterministic placeholder tracks so the radar still renders something when
     * the feed is down. Labelled `sample` and never passed off as live.
     *
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return list<array<string, mixed>>
     */
    private function sampleTracks(array $bounds): array
    {
        $flights = [
            ['ATUTU01', 'Myanmar', 0.30, 0.35, 33000, 480, 275, 12],
            ['ATUTU02', 'Myanmar', 0.62, 0.55, 29000, 510, 95, 0],
            ['ATUTU03', 'Myanmar', 0.45, 0.72, 24000, 430, 160, -8],
            ['ATUTU04', 'Myanmar', 0.18, 0.68, 37000, 845, 250, 0],
            ['ATUTU05', 'Myanmar', 0.75, 0.22, 40000, 870, 62, 2],
            ['ATUTU06', 'Myanmar', 0.55, 0.15, 36000, 830, 210, 0],
            ['ATUTU07', 'Myanmar', 0.86, 0.80, 21000, 470, 320, 6],
        ];

        $spanLat = $bounds['north'] - $bounds['south'];
        $spanLng = $bounds['east'] - $bounds['west'];

        return array_map(
            fn (array $flight): array => $this->track([
                'icao24' => sprintf('sim%s', strtolower(substr(md5($flight[0]), 0, 3))),
                'callsign' => $flight[0],
                'country' => $flight[1],
                'latitude' => round($bounds['south'] + $spanLat * $flight[2], 4),
                'longitude' => round($bounds['west'] + $spanLng * $flight[3], 4),
                'altitude_m' => round($flight[4] / 3.28084),
                'on_ground' => false,
                'velocity_ms' => round($flight[5] / 3.6),
                'true_track' => (float) $flight[6],
                'vertical_rate_ms' => round($flight[7] / 196.85),
                'squawk' => null,
                'position_time' => null,
                'last_contact' => null,
                'source' => 'sample',
            ]),
            $flights,
        );
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array<string, mixed>
     */
    private function degraded(array $bounds, array $budget, string $reason, ?string $override = null): array
    {
        $stale = Cache::get($this->staleKey($bounds));

        if (is_array($stale)) {
            $observedAt = (int) ($stale['observed_at_unix'] ?? now()->getTimestamp());
            $age = max(0, now()->getTimestamp() - $observedAt);

            $stale['source'] = 'stale';
            $stale['age_seconds'] = $age;
            $stale['notice'] = $reason.' Showing the last positions received '.$this->humanAge($age).' ago.';
            $stale['generated_at'] = now()->toIso8601String();
            $stale['budget'] = $budget;

            return $stale;
        }

        if (! (bool) $this->config('sample.enabled', true)) {
            return $this->unavailable($reason);
        }

        $snapshot = $this->package(
            $bounds,
            $this->sampleTracks($bounds),
            'sample',
            now()->getTimestamp(),
            $override ?? $reason.' The aircraft shown are a labelled sample, not live positions.',
        );

        Cache::put($this->snapshotKey($bounds), $snapshot, max(15, $this->int('sample.ttl', 60)));

        return $snapshot;
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array<string, mixed>
     */
    private function unavailable(string $reason): array
    {
        return [
            'source' => 'error',
            'message' => $reason,
            'notice' => $this->config('attribution.notice', ''),
            'attribution' => $this->config('attribution', []),
            'budget' => $this->budget(),
        ];
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     */
    private function cache(string $cacheKey, array $bounds, array $snapshot): void
    {
        $ttl = $this->int('snapshot_ttl', 120);

        Cache::put($cacheKey, $snapshot, $ttl);
        Cache::put($this->staleKey($bounds), $snapshot, max(300, $this->int('stale_ttl', 3600)));
    }

    private function recordCall(): void
    {
        $key = $this->budgetKey();

        // Cache::add seeds the counter so the window always ends at midnight UTC.
        Cache::add($key, 0, max(60, now('UTC')->diffInSeconds(now('UTC')->endOfDay()) + 1));
        Cache::increment($key);
    }

    private function snapshotKey(array $bounds): string
    {
        return self::CACHE_PREFIX.':snapshot:'.$this->boundsHash($bounds);
    }

    private function staleKey(array $bounds): string
    {
        return self::CACHE_PREFIX.':stale:'.$this->boundsHash($bounds);
    }

    private function boundsHash(array $bounds): string
    {
        return substr(md5(sprintf('%.4f|%.4f|%.4f|%.4f', $bounds['south'], $bounds['west'], $bounds['north'], $bounds['east'])), 0, 12);
    }

    private function budgetKey(): string
    {
        return self::CACHE_PREFIX.':calls:'.now('UTC')->toDateString();
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = $this->accessToken();

        return $token === null ? [] : ['Authorization' => 'Bearer '.$token];
    }

    /**
     * Registered credentials raise the ceiling from ~400 to ~4,000 lookups a day.
     * The token is reused until it is close to expiry.
     */
    private function accessToken(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        return Cache::remember(
            self::CACHE_PREFIX.':token',
            max(60, $this->int('token_ttl', 1740)),
            function (): ?string {
                $response = Http::asForm()
                    ->timeout(max(2, $this->int('timeout', 8)))
                    ->post((string) $this->config('token_endpoint'), [
                        'grant_type' => 'client_credentials',
                        'client_id' => (string) $this->config('username'),
                        'client_secret' => (string) $this->config('password'),
                    ]);

                $token = $response->json('access_token');

                if (! $response->successful() || ! is_string($token) || $token === '') {
                    throw new RuntimeException('OpenSky rejected the credentials: '.$response->status());
                }

                return $token;
            },
        );
    }

    private function throttledMessage(Response $response): string
    {
        $retry = $response->header('X-Rate-Limit-Retry-After-Seconds');

        return is_numeric($retry)
            ? 'OpenSky asked us to wait '.(int) $retry.' seconds before the next lookup.'
            : 'OpenSky rate limit reached.';
    }

    private function humanAge(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.' second'.($seconds === 1 ? '' : 's');
        }

        if ($seconds < 3600) {
            return intdiv($seconds, 60).' minute'.(intdiv($seconds, 60) === 1 ? '' : 's');
        }

        return round($seconds / 3600, 1).' hours';
    }

    /**
     * @param  array{south: float, west: float, north: float, east: float}  $bounds
     * @return array<string, mixed>|null
     */
    private function zoneFor(array $bounds): ?array
    {
        foreach ($this->zones() as $zone) {
            if ($zone['bbox'] === $bounds) {
                return $zone;
            }
        }

        return null;
    }

    private function callsign(mixed $value): ?string
    {
        $callsign = strtoupper(trim((string) $value));

        return $callsign === '' ? null : $callsign;
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return config('flight_radar.'.$key, $default);
    }

    private function int(string $key, int $default): int
    {
        return (int) $this->config($key, $default);
    }
}
