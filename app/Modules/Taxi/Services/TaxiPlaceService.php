<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Shared\Support\GeoService;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiSavedPlace;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Place search and reverse geocoding for the ride map picker.
 *
 * Saved places, fixed-route endpoints and the configured landmark list are
 * always searched first so the picker still works without internet. Remote
 * results are proxied through the API, cached and throttled.
 */
class TaxiPlaceService
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * @return list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string, distance_km: float|null}>
     */
    public function search(User $user, string $query, ?float $latitude, ?float $longitude, int $limit): array
    {
        $needle = mb_strtolower(trim($query));
        $limit = max(1, min(15, $limit));

        $candidates = $this->localCandidates($user);

        if ($this->geocodingEnabled() && mb_strlen($needle) >= 2) {
            array_push($candidates, ...$this->remoteSearch($needle, $latitude, $longitude, $limit));
        }

        $matches = array_values(array_filter(
            $candidates,
            fn (array $place) => $this->matches($place, $needle),
        ));

        usort($matches, function (array $a, array $b) use ($needle, $latitude, $longitude): int {
            $score = $this->score($a, $needle) <=> $this->score($b, $needle);

            if ($score !== 0) {
                return $score;
            }

            if ($latitude !== null && $longitude !== null) {
                return $this->distance($a, $latitude, $longitude) <=> $this->distance($b, $latitude, $longitude);
            }

            return strcmp($a['label'], $b['label']);
        });

        $matches = array_slice($matches, 0, $limit);

        return array_map(function (array $place) use ($latitude, $longitude): array {
            $place['distance_km'] = $latitude !== null && $longitude !== null
                ? round($this->distance($place, $latitude, $longitude), 2)
                : null;

            return $place;
        }, $matches);
    }

    /**
     * Resolve a pin drop to a human readable address.
     *
     * @return array{id: string, label: string, address: string, latitude: float, longitude: float, source: string, distance_km: float|null}
     */
    public function reverse(User $user, float $latitude, float $longitude): array
    {
        $nearby = $this->nearestLocal($this->localCandidates($user), $latitude, $longitude);

        if ($nearby !== null) {
            $nearby['latitude'] = $latitude;
            $nearby['longitude'] = $longitude;
            $nearby['distance_km'] = round($this->distance($nearby, $latitude, $longitude), 2);

            return $nearby;
        }

        if ($this->geocodingEnabled()) {
            $remote = $this->remoteReverse($latitude, $longitude);

            if ($remote !== null) {
                return $remote;
            }
        }

        return $this->fallbackPoint($latitude, $longitude);
    }

    /**
     * @return list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>
     */
    private function localCandidates(User $user): array
    {
        $places = [];

        TaxiSavedPlace::query()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get()
            ->each(function (TaxiSavedPlace $place) use (&$places): void {
                $places[] = $this->point(
                    "saved-{$place->id}",
                    (string) $place->label,
                    (string) $place->address,
                    (float) $place->latitude,
                    (float) $place->longitude,
                    'saved',
                );
            });

        foreach ((array) config('atutu.taxi.map.landmarks', []) as $landmark) {
            if (! isset($landmark['latitude'], $landmark['longitude'])) {
                continue;
            }

            $places[] = $this->point(
                'landmark-'.($landmark['key'] ?? md5((string) $landmark['label'])),
                (string) ($landmark['label'] ?? $landmark['address']),
                (string) ($landmark['address'] ?? $landmark['label']),
                (float) $landmark['latitude'],
                (float) $landmark['longitude'],
                'landmark',
            );
        }

        TaxiFixedRoute::query()
            ->active()
            ->get(['id', 'pickup_lat', 'pickup_lng', 'pickup_address', 'dropoff_lat', 'dropoff_lng', 'dropoff_address'])
            ->each(function (TaxiFixedRoute $route) use (&$places): void {
                $places[] = $this->point(
                    "route-{$route->id}-pickup",
                    (string) $route->pickup_address,
                    (string) $route->pickup_address,
                    (float) $route->pickup_lat,
                    (float) $route->pickup_lng,
                    'route',
                );
                $places[] = $this->point(
                    "route-{$route->id}-dropoff",
                    (string) $route->dropoff_address,
                    (string) $route->dropoff_address,
                    (float) $route->dropoff_lat,
                    (float) $route->dropoff_lng,
                    'route',
                );
            });

        return $this->unique($places);
    }

    /**
     * @return list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>
     */
    private function remoteSearch(string $query, ?float $latitude, ?float $longitude, int $limit): array
    {
        $cacheKey = 'taxi:geocode:search:v1:'.sha1(json_encode([
            $query,
            $this->countryCodes(),
            $latitude === null ? null : round($latitude, 2),
            $longitude === null ? null : round($longitude, 2),
            $limit,
        ]));

        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $params = [
            'format' => 'jsonv2',
            'q' => $query,
            'limit' => $limit,
            'addressdetails' => 1,
            'accept-language' => 'en',
        ];

        if ($this->countryCodes() !== '') {
            $params['countrycodes'] = $this->countryCodes();
        }

        if ($latitude !== null && $longitude !== null) {
            $params['viewbox'] = sprintf(
                '%.4f,%.4f,%.4f,%.4f',
                $longitude - 0.35,
                $latitude + 0.35,
                $longitude + 0.35,
                $latitude - 0.35,
            );
            $params['bounded'] = 0;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => $this->userAgent(),
                'Accept-Language' => 'en',
            ])
                ->timeout(max(2, (int) config('atutu.taxi.map.geocoding.timeout_seconds', 6)))
                ->retry(1, 150)
                ->acceptJson()
                ->get((string) config('atutu.taxi.map.geocoding.search_url'), $params);

            if (! $response->ok() || ! is_array($response->json())) {
                return [];
            }

            $places = [];

            foreach ($response->json() as $item) {
                if (! is_array($item) || ! isset($item['lat'], $item['lon'])) {
                    continue;
                }

                $address = (string) ($item['display_name'] ?? '');
                $places[] = $this->point(
                    'geo-'.sha1(($item['osm_type'] ?? '').($item['osm_id'] ?? '').$address),
                    $this->remoteLabel($item, $address),
                    $address,
                    (float) $item['lat'],
                    (float) $item['lon'],
                    'geocode',
                );
            }
        } catch (\Throwable $exception) {
            Log::debug('Taxi geocoding search failed.', ['message' => $exception->getMessage()]);

            return [];
        }

        Cache::put(
            $cacheKey,
            $places,
            max(60, (int) config('atutu.taxi.map.geocoding.cache_seconds', 604800)),
        );

        return $places;
    }

    /**
     * @return array{id: string, label: string, address: string, latitude: float, longitude: float, source: string, distance_km: float|null}|null
     */
    private function remoteReverse(float $latitude, float $longitude): ?array
    {
        $cacheKey = sprintf('taxi:geocode:reverse:v1:%.4f:%.4f', $latitude, $longitude);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => $this->userAgent(),
                'Accept-Language' => 'en',
            ])
                ->timeout(max(2, (int) config('atutu.taxi.map.geocoding.timeout_seconds', 6)))
                ->retry(1, 150)
                ->acceptJson()
                ->get((string) config('atutu.taxi.map.geocoding.reverse_url'), [
                    'format' => 'jsonv2',
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'zoom' => 18,
                    'addressdetails' => 1,
                    'accept-language' => 'en',
                ]);

            if (! $response->ok()) {
                return null;
            }

            $item = $response->json();

            if (! is_array($item) || ! isset($item['display_name'])) {
                return null;
            }

            $address = (string) $item['display_name'];
            $place = $this->point(
                'pin-'.sha1((string) $latitude.(string) $longitude.$address),
                $this->remoteLabel($item, $address),
                $address,
                $latitude,
                $longitude,
                'geocode',
            );
            $place['distance_km'] = null;
        } catch (\Throwable $exception) {
            Log::debug('Taxi reverse geocoding failed.', ['message' => $exception->getMessage()]);

            return null;
        }

        Cache::put(
            $cacheKey,
            $place,
            max(60, (int) config('atutu.taxi.map.geocoding.cache_seconds', 604800)),
        );

        return $place;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function remoteLabel(array $item, string $address): string
    {
        foreach (['name', 'display_name'] as $key) {
            $value = trim((string) ($item[$key] ?? ''));

            if ($value !== '') {
                return $key === 'display_name'
                    ? trim(explode(',', $value)[0])
                    : $value;
            }
        }

        return $address !== '' ? trim(explode(',', $address)[0]) : 'Dropped pin';
    }

    /**
     * @param  list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>  $places
     * @return array{id: string, label: string, address: string, latitude: float, longitude: float, source: string, distance_km: float|null}
     */
    private function fallbackPoint(float $latitude, float $longitude): array
    {
        $coords = sprintf('%.5f, %.5f', $latitude, $longitude);

        return [
            'id' => 'pin-'.sha1($coords),
            'label' => 'Dropped pin',
            'address' => $coords,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'source' => 'pin',
            'distance_km' => null,
        ];
    }

    /**
     * @param  list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>  $places
     * @return array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}|null
     */
    private function nearestLocal(array $places, float $latitude, float $longitude): ?array
    {
        $nearest = null;
        $nearestKm = 0.05;

        foreach ($places as $place) {
            $km = $this->distance($place, $latitude, $longitude);

            if ($km <= $nearestKm) {
                $nearest = $place;
                $nearestKm = $km;
            }
        }

        return $nearest;
    }

    /**
     * @param  array{label: string, address: string}  $place
     */
    private function matches(array $place, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        return str_contains(mb_strtolower($place['label'].' '.$place['address']), $needle);
    }

    /**
     * @param  array{label: string, address: string}  $place
     */
    private function score(array $place, string $needle): int
    {
        $label = mb_strtolower($place['label']);
        $address = mb_strtolower($place['address']);

        if ($label === $needle) {
            return 0;
        }

        if (str_starts_with($label, $needle) || str_starts_with($address, $needle)) {
            return 1;
        }

        return 2;
    }

    /**
     * @param  array{latitude: float, longitude: float}  $place
     */
    private function distance(array $place, float $latitude, float $longitude): float
    {
        return $this->geo->distanceKm(
            $latitude,
            $longitude,
            (float) $place['latitude'],
            (float) $place['longitude'],
        );
    }

    /**
     * @param  list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>  $places
     * @return list<array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}>
     */
    private function unique(array $places): array
    {
        $seen = [];

        return array_values(array_filter($places, function (array $place) use (&$seen): bool {
            $key = sprintf('%.5f,%.5f', $place['latitude'], $place['longitude']);

            if (isset($seen[$key])) {
                return false;
            }

            $seen[$key] = true;

            return true;
        }));
    }

    /**
     * @return array{id: string, label: string, address: string, latitude: float, longitude: float, source: string}
     */
    private function point(string $id, string $label, string $address, float $latitude, float $longitude, string $source): array
    {
        return [
            'id' => $id,
            'label' => $label !== '' ? $label : $address,
            'address' => $address !== '' ? $address : $label,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'source' => $source,
        ];
    }

    private function geocodingEnabled(): bool
    {
        return (bool) config('atutu.taxi.map.geocoding.enabled', true);
    }

    private function countryCodes(): string
    {
        return trim((string) config('atutu.taxi.map.geocoding.country_codes', ''));
    }

    private function userAgent(): string
    {
        $configured = trim((string) config('atutu.taxi.map.geocoding.user_agent', ''));

        return $configured !== ''
            ? $configured
            : config('app.name', 'Atutu').' Taxi ('.config('app.url', 'http://localhost').')';
    }
}
