<?php

declare(strict_types=1);

namespace App\Modules\Territory\Support;

use Illuminate\Validation\ValidationException;

/**
 * The arithmetic of a boundary ring, with no database and no map library in sight.
 *
 * A ring is a list of `[lng, lat]` pairs in GeoJSON order — longitude first, because
 * that is what a drawn polygon and a Leaflet layer both hand over, and reversing it
 * somewhere in the middle is how a township ends up in the Indian Ocean.
 *
 * Everything here is plain PHP on purpose. MySQL and SQLite disagree about spatial
 * types and neither is installed on this project's dev snapshot, so containment is
 * computed in one place, in one language, and the engines are only ever asked to
 * narrow the candidate rows with a bounding box.
 */
final class GeoRing
{
    private const KM_PER_DEGREE = 111.045;

    /**
     * A triangle is the least a ring can mean anything as, and a closed ring repeats
     * its first point, so four pairs is the floor.
     */
    public const MIN_POINTS = 4;

    public const MAX_POINTS = 2000;

    /**
     * @param  array<array-key, mixed>  $ring
     * @return list<array{0: float, 1: float}>
     */
    public static function normalise(array $ring, string $field = 'ring'): array
    {
        $points = [];

        foreach ($ring as $pair) {
            if (! is_array($pair) && ! is_object($pair)) {
                continue;
            }

            $pair = array_values((array) $pair);

            if (count($pair) < 2) {
                continue;
            }

            [$lng, $lat] = $pair;

            if (! is_numeric($lng) || ! is_numeric($lat)) {
                continue;
            }

            $lng = (float) $lng;
            $lat = (float) $lat;

            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                continue;
            }

            // Six decimals is about ten centimetres; a traced outline saved with the
            // fourteen digits a map editor emits is noise the ring does not need.
            $lng = round($lng, 6);
            $lat = round($lat, 6);

            $last = end($points);

            if ($last !== false && $last[0] === $lng && $last[1] === $lat) {
                continue;
            }

            $points[] = [$lng, $lat];
        }

        if (count($points) > 1) {
            $first = $points[0];
            $final = $points[count($points) - 1];

            if ($first !== $final) {
                $points[] = [$first[0], $first[1]];
            }
        }

        if (count($points) < self::MIN_POINTS) {
            throw ValidationException::withMessages([
                $field => ['A boundary needs at least three distinct corners before it encloses anything.'],
            ]);
        }

        if (count($points) > self::MAX_POINTS) {
            throw ValidationException::withMessages([
                $field => [sprintf(
                    'That outline has %d corners; simplify it to %d or fewer.',
                    count($points),
                    self::MAX_POINTS,
                )],
            ]);
        }

        return $points;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $ring
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public static function bounds(array $ring): array
    {
        $minLat = $minLng = INF;
        $maxLat = $maxLng = -INF;

        foreach ($ring as [$lng, $lat]) {
            $minLat = min($minLat, $lat);
            $maxLat = max($maxLat, $lat);
            $minLng = min($minLng, $lng);
            $maxLng = max($maxLng, $lng);
        }

        return ['min_lat' => $minLat, 'max_lat' => $maxLat, 'min_lng' => $minLng, 'max_lng' => $maxLng];
    }

    /**
     * Even-odd ray casting east from the point.
     *
     * A point exactly on an edge counts as inside, since a merchant walking up to a
     * township line should hear "yours" rather than a coin toss.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function contains(array $ring, float $latitude, float $longitude): bool
    {
        $bounds = self::bounds($ring);

        if ($longitude < $bounds['min_lng'] || $longitude > $bounds['max_lng']
            || $latitude < $bounds['min_lat'] || $latitude > $bounds['max_lat']) {
            return false;
        }

        $inside = false;
        $count = count($ring);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];

            $straddles = ($yi > $latitude) !== ($yj > $latitude);

            if (! $straddles) {
                continue;
            }

            $crossing = $xj === $xi
                ? $xi
                : $xi + ($latitude - $yi) / ($yj - $yi) * ($xj - $xi);

            if ($longitude < $crossing) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * Rough area from the shoelace formula on an equirectangular projection.
     *
     * Good to well under one percent at township size and far cheaper than a spherical
     * polygon integral; it is used to rank and sanity-check a ring, never to bill.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function areaKm2(array $ring): float
    {
        $bounds = self::bounds($ring);
        $scaleX = cos(deg2rad(($bounds['min_lat'] + $bounds['max_lat']) / 2)) * self::KM_PER_DEGREE;
        $scaleY = self::KM_PER_DEGREE;

        $sum = 0.0;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            $j = ($i + 1) % $count;
            $sum += ($ring[$i][0] * $scaleX) * ($ring[$j][1] * $scaleY)
                - ($ring[$j][0] * $scaleX) * ($ring[$i][1] * $scaleY);
        }

        return round(abs($sum) / 2, 3);
    }

    /**
     * Where to put the label, and roughly where to centre a map.
     *
     * The polygon centroid rather than the mean of the corners, because a township
     * shaped like a boot has its centre of mass outside the average of its vertices.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     * @return array{0: float, 1: float}
     */
    public static function centroid(array $ring): array
    {
        $area = 0.0;
        $centroidLng = 0.0;
        $centroidLat = 0.0;
        $count = count($ring);

        for ($i = 0; $i < $count; $i++) {
            $j = ($i + 1) % $count;
            $cross = $ring[$i][0] * $ring[$j][1] - $ring[$j][0] * $ring[$i][1];

            $area += $cross;
            $centroidLng += ($ring[$i][0] + $ring[$j][0]) * $cross;
            $centroidLat += ($ring[$i][1] + $ring[$j][1]) * $cross;
        }

        if (abs($area) < 1e-12) {
            $latitudes = array_column($ring, 1);
            $longitudes = array_column($ring, 0);

            return [array_sum($longitudes) / $count, array_sum($latitudes) / $count];
        }

        $area /= 2;

        return [
            round($centroidLng / (6 * $area), 6),
            round($centroidLat / (6 * $area), 6),
        ];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function hash(array $ring): string
    {
        return md5(json_encode($ring));
    }
}
