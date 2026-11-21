<?php

namespace App\Modules\Shared\Support;

final class GeoService
{
    private const EARTH_RADIUS_KM = 6371.0;

    public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $latDelta = deg2rad($toLat - $fromLat);
        $lngDelta = deg2rad($toLng - $fromLng);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($lngDelta / 2) ** 2;

        return self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Square around the centre that is safe to use as a SQL pre-filter.
     * The caller still has to drop rows outside the circular radius.
     *
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public function boundingBox(float $latitude, float $longitude, float $radiusKm): array
    {
        $radiusKm = max(0.0, $radiusKm);
        $latDelta = $radiusKm / 111.045;
        $lngDelta = $radiusKm / (max(abs(cos(deg2rad($latitude))), 0.01) * 111.045);

        return [
            'min_lat' => max(-90.0, $latitude - $latDelta),
            'max_lat' => min(90.0, $latitude + $latDelta),
            'min_lng' => max(-180.0, $longitude - $lngDelta),
            'max_lng' => min(180.0, $longitude + $lngDelta),
        ];
    }
}
