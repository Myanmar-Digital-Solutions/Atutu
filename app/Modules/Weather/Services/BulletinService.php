<?php

namespace App\Modules\Weather\Services;

use App\Modules\Weather\Models\HazardBulletin;
use App\Modules\Weather\Support\HazardAlert;
use Illuminate\Database\Eloquent\Collection;

/**
 * Turns operator-published bulletins into the same alert shape the machine
 * feeds emit, so the merged disaster report cannot tell them apart.
 */
class BulletinService
{
    /**
     * @return array{status: string, updated_at: ?string, bulletins: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    public function forCoordinates(float $latitude, float $longitude, ?int $limit = null): array
    {
        if (! (bool) config('weather.hazards.enabled', true) || ! (bool) config('weather.hazards.bulletins.enabled', true)) {
            return ['status' => 'disabled', 'updated_at' => null, 'bulletins' => [], 'alerts' => []];
        }

        $rows = $this->query($latitude, $longitude);

        if ($rows->isEmpty()) {
            return ['status' => 'ok', 'updated_at' => now()->toIso8601String(), 'bulletins' => [], 'alerts' => []];
        }

        $within = $rows
            ->map(fn (HazardBulletin $bulletin) => [$this->present($bulletin, $latitude, $longitude), $bulletin])
            ->filter(static fn (array $pair) => $pair[1]->radius_km === 0
                || $pair[0]['distance_km'] === null
                || $pair[0]['distance_km'] <= $pair[1]->radius_km)
            ->sortBy(static fn (array $pair) => $pair[0]['sort_key'])
            ->take(max(1, $limit ?? (int) config('weather.hazards.max_alerts', 12)))
            ->values();

        return [
            'status' => 'ok',
            'updated_at' => now()->toIso8601String(),
            'bulletins' => $within->map(static fn (array $pair) => $pair[0])->all(),
            'alerts' => $within->map(static fn (array $pair) => $pair[0]['alert'])->all(),
        ];
    }

    /**
     * @return Collection<int, HazardBulletin>
     */
    private function query(float $latitude, float $longitude): Collection
    {
        try {
            return HazardBulletin::query()
                ->covering($latitude, $longitude)
                ->orderByDesc('published_at')
                ->limit(50)
                ->get();
        } catch (\Throwable $exception) {
            report($exception);

            return new Collection();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(HazardBulletin $bulletin, float $latitude, float $longitude): array
    {
        $radius = max(0, (int) $bulletin->radius_km);
        $distance = $bulletin->lat === null || $bulletin->lng === null
            ? null
            : round($this->haversineKm($latitude, $longitude, (float) $bulletin->lat, (float) $bulletin->lng), 1);

        $alert = HazardAlert::make(
            'bulletin:'.$bulletin->id,
            (string) $bulletin->hazard,
            (string) $bulletin->severity,
            (string) $bulletin->title,
            (string) ($bulletin->title_myanmar ?: $bulletin->title),
            (string) ($bulletin->body_myanmar ?: $bulletin->body),
            [
                'body_en' => (string) $bulletin->body,
                'date' => $bulletin->published_at->toDateString(),
                'starts_at' => $bulletin->published_at->toIso8601String(),
                'ends_at' => $bulletin->expires_at?->toIso8601String(),
                'advice' => (array) ($bulletin->advice ?? []),
                'source' => (string) $bulletin->source_name,
                'source_url' => $bulletin->source_url,
                'place' => $bulletin->place,
                'distance_km' => $distance,
                'radius_km' => $radius,
                'bulletin_id' => $bulletin->id,
            ],
        );

        return [
            'id' => $bulletin->id,
            'hazard' => (string) $bulletin->hazard,
            'place' => $bulletin->place,
            'distance_km' => $distance,
            'radius_km' => $radius,
            'published_at' => $bulletin->published_at->toIso8601String(),
            'expires_at' => $bulletin->expires_at?->toIso8601String(),
            'sort_key' => HazardAlert::sortKey($alert),
            'alert' => $alert,
        ];
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadius * atan2(sqrt($a), sqrt(1 - $a));
    }
}
