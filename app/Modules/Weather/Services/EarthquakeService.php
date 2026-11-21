<?php

namespace App\Modules\Weather\Services;

use App\Modules\Shared\Support\GeoService;
use App\Modules\Weather\Support\FeedCache;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Shaky-ground and tsunami signals from the USGS earthquake catalogue.
 *
 * The catalogue is the fastest public source for Myanmar — it carries no
 * government warning status, so every alert says what it is derived from.
 */
class EarthquakeService
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * @return array{status: string, updated_at: ?string, events: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    public function near(float $latitude, float $longitude): array
    {
        $config = (array) config('weather.hazards.earthquake', []);

        if (! (bool) ($config['enabled'] ?? true) || ! (bool) config('weather.hazards.enabled', true)) {
            return $this->empty('disabled');
        }

        $latitude = round($latitude, 2);
        $longitude = round($longitude, 2);
        $cacheKey = sprintf('hazards:quake:v1:%.2f:%.2f', $latitude, $longitude);
        $ttl = max(60, (int) ($config['cache_ttl'] ?? 300));

        $events = FeedCache::remember($cacheKey, $ttl, fn () => $this->fetch($latitude, $longitude, $config));

        if (! $events['ok']) {
            return $this->empty('unavailable');
        }

        $events = (array) $events['value'];

        return [
            'status' => 'ok',
            'updated_at' => now()->toIso8601String(),
            'events' => $events,
            'alerts' => $this->alerts($events, $config, (array) config('weather.hazards.tsunami', [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>|null  null when the catalogue is unreachable
     */
    private function fetch(float $latitude, float $longitude, array $config): ?array
    {
        $since = CarbonImmutable::now('UTC')->subHours(max(1, (int) ($config['within_hours'] ?? 72)));

        try {
            $response = Http::timeout($this->timeout())
                ->retry(1, 150)
                ->acceptJson()
                ->get((string) ($config['endpoint'] ?? 'https://earthquake.usgs.gov/fdsnws/event/1/query'), [
                    'format' => 'geojson',
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'maxradiuskm' => max(50, (float) ($config['radius_km'] ?? 800)),
                    'minmagnitude' => max(0.1, (float) ($config['local_magnitude'] ?? 3)),
                    'starttime' => $since->format('Y-m-d'),
                    'orderby' => 'time',
                    'limit' => max(1, min(50, (int) ($config['limit'] ?? 10))),
                ]);

            if ($response->failed()) {
                return null;
            }

            $features = (array) $response->json('features', []);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }

        $events = [];

        foreach ($features as $feature) {
            $parsed = $this->event((array) $feature, $latitude, $longitude);

            if ($parsed !== null) {
                $events[] = $parsed;
            }
        }

        usort($events, static fn (array $a, array $b): int => $b['occurred_at'] <=> $a['occurred_at']);

        return $events;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function event(array $feature, float $latitude, float $longitude): ?array
    {
        $properties = (array) ($feature['properties'] ?? []);
        $coordinates = (array) ($feature['geometry']['coordinates'] ?? []);

        $magnitude = isset($properties['mag']) ? round((float) $properties['mag'], 1) : null;
        $eventLatitude = isset($coordinates[1]) ? (float) $coordinates[1] : null;
        $eventLongitude = isset($coordinates[0]) ? (float) $coordinates[0] : null;
        $occurredAt = isset($properties['time']) ? (int) ($properties['time'] / 1000) : null;

        if ($magnitude === null || $eventLatitude === null || $eventLongitude === null || ! $occurredAt) {
            return null;
        }

        $occurred = CarbonImmutable::createFromTimestamp($occurredAt, 'UTC');

        return [
            'id' => (string) (($properties['ids'] ?? null) ? trim((string) $properties['ids'], ',') : ($feature['id'] ?? '')),
            'magnitude' => $magnitude,
            'depth_km' => isset($coordinates[2]) ? round((float) $coordinates[2], 1) : null,
            'place' => (string) ($properties['place'] ?? 'Unknown location'),
            'title' => (string) ($properties['title'] ?? ''),
            'latitude' => round($eventLatitude, 3),
            'longitude' => round($eventLongitude, 3),
            'distance_km' => round($this->geo->distanceKm($latitude, $longitude, $eventLatitude, $eventLongitude), 1),
            'occurred_at' => $occurred->setTimezone('Asia/Yangon')->toIso8601String(),
            'ago' => HazardAlert::sinceLabel($occurred),
            'tsunami' => (bool) ($properties['tsunami'] ?? false),
            'felt' => isset($properties['felt']) ? (int) $properties['felt'] : null,
            'intensity' => isset($properties['mmi']) ? round((float) $properties['mmi'], 1) : null,
            'status' => (string) ($properties['status'] ?? ''),
            'url' => (string) ($properties['url'] ?? ''),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $tsunamiConfig
     * @return list<array<string, mixed>>
     */
    private function alerts(array $events, array $config, array $tsunamiConfig): array
    {
        $alerts = [];
        $alertMagnitude = (float) ($config['min_magnitude'] ?? 4.5);
        $localMagnitude = (float) ($config['local_magnitude'] ?? 3);
        $localRadius = (float) ($config['local_radius_km'] ?? 150);

        $candidates = $events;

        usort($candidates, static fn (array $a, array $b): int => $b['magnitude'] <=> $a['magnitude']);

        foreach (array_slice($candidates, 0, 3) as $event) {
            $severity = $this->severity($event, $alertMagnitude, $localMagnitude, $localRadius);

            if ($severity !== null) {
                $distance = (float) $event['distance_km'];
                $place = $this->friendlyPlace((string) $event['place'], $distance);

                $alerts[] = HazardAlert::make(
                    'earthquake-'.$event['id'],
                    HazardCatalog::EARTHQUAKE,
                    $severity,
                    sprintf('Earthquake M%s %s', number_format((float) $event['magnitude'], 1), $event['ago']),
                    sprintf('ငလျင် M%s %s တာဝေးတွင်', number_format((float) $event['magnitude'], 1), $place),
                    sprintf(
                        'A magnitude %s earthquake %s %s. Depth %s km. %s',
                        number_format((float) $event['magnitude'], 1),
                        $distance < 1 ? 'directly under you' : sprintf('%s km from you', number_format($distance)),
                        $place,
                        $event['depth_km'] !== null ? number_format((float) $event['depth_km'], 1) : 'unknown',
                        $event['felt'] ? sprintf('%d people reported feeling it.', (int) $event['felt']) : 'No felt reports yet.',
                    ),
                    [
                        'starts_at' => $event['occurred_at'],
                        'distance_km' => $distance,
                        'place' => $place,
                        'magnitude' => $event['magnitude'],
                        'depth_km' => $event['depth_km'],
                        'value' => $event['magnitude'],
                        'unit' => 'M',
                        'source' => 'USGS',
                        'source_url' => $event['url'] ?: null,
                        'advice' => $this->advice($severity),
                    ],
                );
            }

            $tsunami = $this->tsunamiAlert($event, $tsunamiConfig);

            if ($tsunami !== null) {
                $alerts[] = $tsunami;
            }
        }

        return $alerts;
    }

    private function severity(array $event, float $alertMagnitude, float $localMagnitude, float $localRadius): ?string
    {
        $magnitude = (float) $event['magnitude'];
        $distance = (float) $event['distance_km'];

        if ($magnitude >= 7 || ($magnitude >= 6 && $distance <= 300)) {
            return HazardAlert::DANGER;
        }

        if ($magnitude >= $alertMagnitude && $distance <= 500) {
            return HazardAlert::WARNING;
        }

        if ($magnitude >= 5.5) {
            return HazardAlert::WARNING;
        }

        if ($magnitude >= $localMagnitude && $distance <= $localRadius) {
            return HazardAlert::WATCH;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function tsunamiAlert(array $event, array $config): ?array
    {
        if (! (bool) ($config['enabled'] ?? true)) {
            return null;
        }

        $magnitude = (float) $event['magnitude'];
        $depth = $event['depth_km'] === null ? null : (float) $event['depth_km'];
        $distance = (float) $event['distance_km'];

        if ($distance > (float) ($config['max_distance_km'] ?? 600)) {
            return null;
        }

        $shallow = $depth === null || $depth <= (float) ($config['shallow_depth_km'] ?? 70);
        $flagged = $event['tsunami'] && $magnitude >= 5;
        $major = $magnitude >= (float) ($config['min_magnitude'] ?? 6.5);

        if (! $shallow || (! $flagged && ! $major)) {
            return null;
        }

        return HazardAlert::make(
            'tsunami-'.$event['id'],
            HazardCatalog::TSUNAMI,
            $flagged ? HazardAlert::DANGER : HazardAlert::WARNING,
            $flagged ? 'Tsunami signal issued for this quake' : 'Large undersea earthquake',
            $flagged ? 'ဆူနာမီသတိပေးချက် ထုတ်ပြန်ခံရနိုင်သည်' : 'ပင်လယ်အောက်၌ ငလျင်အားကြီးတစ်ခု',
            sprintf(
                'A magnitude %s earthquake %s km away is large%s enough to disturb the sea surface. Move away from the coast, rivers and low-lying beaches until officials say otherwise.',
                number_format($magnitude, 1),
                number_format($distance),
                $flagged ? ' and has been flagged for a tsunami warning' : '',
            ),
            [
                'starts_at' => $event['occurred_at'],
                'distance_km' => $distance,
                'place' => $event['place'],
                'magnitude' => $event['magnitude'],
                'depth_km' => $event['depth_km'],
                'value' => $magnitude,
                'unit' => 'M',
                'source' => 'USGS',
                'source_url' => $event['url'] ?: null,
                'advice' => [
                    'Leave the shoreline immediately and move to high ground or inland.',
                    'Stay away until local authorities lift the warning — waves arrive in series.',
                ],
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function advice(string $severity): array
    {
        if ($severity === HazardAlert::DANGER) {
            return [
                'Drop, cover and hold on until the shaking stops, then move to open ground.',
                'Stay out of damaged buildings and expect aftershocks for hours or days.',
            ];
        }

        if ($severity === HazardAlert::WARNING) {
            return [
                'Keep away from windows, tall shelves and unreinforced masonry.',
                'Have a torch, water and your ID ready in case aftershocks follow.',
            ];
        }

        return [
            'Light shaking is unlikely to cause damage, but check for falling objects.',
            'If you are on an upper floor, the movement can feel stronger than it was.',
        ];
    }

    /**
     * "27 km SW of Minbu, Burma (Myanmar)" reads better as "near Minbu".
     */
    private function friendlyPlace(string $place, float $distance): string
    {
        $clean = preg_replace('/\s*,?\s*Burma \(Myanmar\)\s*$/iu', '', $place) ?? $place;
        $clean = trim((string) preg_replace('/^\d+(?:\.\d+)?\s*(?:km|mi)\s*[NSEW]+\s+of\s+/iu', '', $clean));
        $clean = rtrim($clean, ',. ');

        if ($clean === '') {
            return $distance < 1 ? 'at your location' : sprintf('%.0f km away', $distance);
        }

        return $distance <= 25 ? $clean : 'near '.$clean;
    }

    /**
     * @return array{status: string, updated_at: ?string, events: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    private function empty(string $status): array
    {
        return ['status' => $status, 'updated_at' => null, 'events' => [], 'alerts' => []];
    }

    private function timeout(): int
    {
        return max(2, (int) config('weather.timeout', 8));
    }
}
