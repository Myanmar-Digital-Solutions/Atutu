<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Shared\Support\GeoService;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiFixedRoute;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class TaxiPricingService
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * Straight-line distance in kilometres.
     */
    public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        return round($this->geo->distanceKm($fromLat, $fromLng, $toLat, $toLng), 3);
    }

    /**
     * Road distance is approximated from the straight line. Riders see the
     * same factor used for pricing, so the estimate stays explainable.
     */
    public function roadDistanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $factor = max(1.0, (float) config('atutu.taxi.road_factor', 1.3));

        return round(max(0.1, $this->distanceKm($fromLat, $fromLng, $toLat, $toLng) * $factor), 2);
    }

    public function durationMinutes(float $distanceKm): int
    {
        $speed = max(5.0, (float) config('atutu.taxi.average_speed_kmh', 24));

        return max(1, (int) ceil($distanceKm / $speed * 60));
    }

    /**
     * Distance and duration across pickup, optional stops and the dropoff.
     *
     * @param  array<int, array{latitude: float, longitude: float, address?: string}>  $stops
     * @return array{distance_km: float, duration_minutes: int}
     */
    public function routeMetrics(
        float $pickupLat,
        float $pickupLng,
        float $dropoffLat,
        float $dropoffLng,
        array $stops = [],
    ): array {
        $points = [
            [$pickupLat, $pickupLng],
            ...array_map(
                fn (array $stop) => [(float) $stop['latitude'], (float) $stop['longitude']],
                array_values($stops),
            ),
            [$dropoffLat, $dropoffLng],
        ];

        $distance = 0.0;
        $minutes = 0;

        for ($i = 1; $i < count($points); $i++) {
            $leg = $this->roadDistanceKm($points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1]);
            $distance += $leg;
            $minutes += $this->durationMinutes($leg);
        }

        return [
            'distance_km' => round(max(0.1, $distance), 2),
            'duration_minutes' => max(1, $minutes),
        ];
    }

    /**
     * @return array{
     *     distance_km: float,
     *     duration_minutes: int,
     *     surge_multiplier: float,
     *     base_fare: int,
     *     distance_fare: int,
     *     time_fare: int,
     *     minimum_adjustment: int,
     *     fare_cap_adjustment: int,
     *     night_surcharge: int,
     *     peak_surcharge: int,
     *     weather_surcharge: int,
     *     luggage_fee: int,
     *     fare_portion: int,
     *     long_distance_km: float,
     *     fare_min: int,
     *     fare_max: int,
     *     total_fare: int,
     *     fare_mode: string,
     *     offered_fare: int|null,
     *     fixed_route_fare: int|null
     * }
     */
    public function estimate(
        float $pickupLat,
        float $pickupLng,
        float $dropoffLat,
        float $dropoffLng,
        TaxiVehicleType $type,
        ?float $surge = null,
        string $fareMode = TaxiVehicleType::MODE_METERED,
        array $stops = [],
        ?int $offeredFare = null,
        ?int $fixedRouteFare = null,
        ?CarbonInterface $at = null,
        bool $hasLuggage = false,
    ): array {
        $metrics = $this->routeMetrics($pickupLat, $pickupLng, $dropoffLat, $dropoffLng, $stops);
        $surge ??= $this->surgeMultiplier($pickupLat, $pickupLng, $type);

        return $this->calculate(
            $type,
            $metrics['distance_km'],
            $metrics['duration_minutes'],
            $fareMode,
            $surge,
            $offeredFare,
            $fixedRouteFare,
            $at ?? now(),
            $hasLuggage,
        );
    }

    /**
     * Price a trip from already-known distance and duration. Kept separate
     * from route lookup so the admin calculator can price any distance.
     *
     * @return array{
     *     distance_km: float,
     *     duration_minutes: int,
     *     surge_multiplier: float,
     *     base_fare: int,
     *     distance_fare: int,
     *     time_fare: int,
     *     minimum_adjustment: int,
     *     fare_cap_adjustment: int,
     *     night_surcharge: int,
     *     peak_surcharge: int,
     *     weather_surcharge: int,
     *     luggage_fee: int,
     *     fare_portion: int,
     *     long_distance_km: float,
     *     fare_min: int,
     *     fare_max: int,
     *     total_fare: int,
     *     fare_mode: string,
     *     offered_fare: int|null,
     *     fixed_route_fare: int|null
     * }
     */
    public function calculate(
        TaxiVehicleType $type,
        float $distance,
        int $duration,
        string $fareMode = TaxiVehicleType::MODE_METERED,
        float $surge = 1.0,
        ?int $offeredFare = null,
        ?int $fixedRouteFare = null,
        ?CarbonInterface $at = null,
        bool $hasLuggage = false,
        bool $includeSurcharges = true,
    ): array {
        $distance = max(0.0, $distance);
        $duration = max(0, $duration);
        $surge = max(1.0, $surge);

        $base = (int) $type->base_fare;
        $distanceFare = $this->distanceFareFor($type, $distance);
        $timeFare = $duration * (int) $type->per_minute_fare;

        $preSurge = $base + $distanceFare + $timeFare;
        $minimumFare = max(0, (int) $type->minimum_fare);

        $minimumAdjustment = 0;
        $surchargeBase = 0;
        $capAdjustment = 0;

        if ($fareMode === TaxiVehicleType::MODE_NEGOTIATED) {
            // The agreed fare is not scaled by surge or capped; only the
            // platform minimum still applies.
            $fare = max(1, (int) ($offeredFare ?? $preSurge));
            $surge = 1.0;
            $minimumAdjustment = max(0, $minimumFare - $fare);
            $fare += $minimumAdjustment;
        } elseif ($fareMode === TaxiVehicleType::MODE_ROUTE) {
            $fare = max(0, (int) ($fixedRouteFare ?? $preSurge));
            $surge = 1.0;
            $surchargeBase = $fare;
        } elseif ($fareMode === TaxiVehicleType::MODE_KILOMETRE) {
            $distanceFare = $this->distanceFareFor($type, $distance, $type->kilometreFare());
            $kilometreFare = (int) round($distanceFare * $surge);
            $fare = $kilometreFare;
            $minimumAdjustment = max(0, $minimumFare - $fare);
            $fare += $minimumAdjustment;
            [$fare, $capAdjustment] = $this->applyFareCap($fare, $type);
            $surchargeBase = $fare;
            $distanceFare = $kilometreFare;
            $timeFare = 0;
        } else {
            // Metered and fixed both start from base + distance + time.
            $fare = (int) round($preSurge * $surge);
            $minimumAdjustment = max(0, $minimumFare - $fare);
            $fare += $minimumAdjustment;
            [$fare, $capAdjustment] = $this->applyFareCap($fare, $type);
            $surchargeBase = $fare;
        }

        $nightSurcharge = $includeSurcharges
            ? $this->nightSurcharge($surchargeBase, $type, $at)
            : 0;
        $peakSurcharge = $includeSurcharges && $fareMode !== TaxiVehicleType::MODE_NEGOTIATED
            ? $this->peakSurcharge($surchargeBase, $type, $at)
            : 0;
        $weatherSurcharge = $includeSurcharges && $fareMode !== TaxiVehicleType::MODE_NEGOTIATED
            ? $this->weatherSurcharge($surchargeBase)
            : 0;

        $luggageFee = $hasLuggage ? max(0, (int) $type->luggage_fee) : 0;
        $total = $this->roundUp($fare + $nightSurcharge + $peakSurcharge + $weatherSurcharge + $luggageFee);

        [$fareMin, $fareMax] = $this->fareRange($total, $fareMode);

        $longDistanceKm = $type->hasDistanceTier()
            ? max(0.0, round($distance - (float) $type->long_distance_after_km, 2))
            : 0.0;

        return [
            'distance_km' => round($distance, 2),
            'duration_minutes' => $duration,
            'surge_multiplier' => round($surge, 2),
            'base_fare' => $base,
            'distance_fare' => $distanceFare,
            'time_fare' => $timeFare,
            'minimum_adjustment' => $minimumAdjustment,
            'fare_cap_adjustment' => $capAdjustment,
            'night_surcharge' => $nightSurcharge,
            'peak_surcharge' => $peakSurcharge,
            'weather_surcharge' => $weatherSurcharge,
            'luggage_fee' => $luggageFee,
            'fare_portion' => $fare,
            'long_distance_km' => $longDistanceKm,
            'fare_min' => $fareMin,
            'fare_max' => $fareMax,
            'total_fare' => $total,
            'fare_mode' => $fareMode,
            'offered_fare' => $offeredFare,
            'fixed_route_fare' => $fixedRouteFare,
        ];
    }

    /**
     * Kilometre charge, applying the long-distance tier when configured.
     */
    public function distanceFareFor(TaxiVehicleType $type, float $distance, ?int $perKm = null): int
    {
        $distance = max(0.0, $distance);
        $perKm = max(0, $perKm ?? (int) $type->per_km_fare);

        if (! $type->hasDistanceTier()) {
            return (int) round($distance * $perKm);
        }

        $threshold = max(0.0, (float) $type->long_distance_after_km);
        $longPerKm = max(0, (int) $type->long_distance_per_km_fare);
        $shortKm = min($distance, $threshold);
        $longKm = max(0.0, $distance - $threshold);

        return (int) round($shortKm * $perKm + $longKm * $longPerKm);
    }

    /**
     * @return array{0: int, 1: int} Capped fare and the amount removed by the cap.
     */
    public function applyFareCap(int $fare, TaxiVehicleType $type): array
    {
        $fare = max(0, $fare);
        $cap = $type->maxFare();

        if ($cap <= 0 || $fare <= $cap) {
            return [$fare, 0];
        }

        return [$cap, $fare - $cap];
    }

    /**
     * Metered fare for an arbitrary distance with no time/weather surcharges.
     * Used by the admin fare table and the calculator summary.
     */
    public function sampleFare(
        TaxiVehicleType $type,
        float $distanceKm,
        ?string $fareMode = null,
    ): int {
        $distanceKm = max(0.0, $distanceKm);

        return $this->calculate(
            $type,
            $distanceKm,
            $this->durationMinutes($distanceKm),
            $fareMode ?? TaxiVehicleType::MODE_METERED,
            1.0,
            null,
            null,
            null,
            false,
            false,
        )['total_fare'];
    }

    /**
     * Distance at which the minimum fare stops binding, rounded to 0.5 km.
     */
    public function minimumFareDistanceKm(TaxiVehicleType $type): float
    {
        if ((int) $type->minimum_fare <= 0) {
            return 0.0;
        }

        for ($km = 0.5; $km <= 100.0; $km += 0.5) {
            if ($this->sampleFare($type, $km) > (int) $type->minimum_fare) {
                return round($km, 1);
            }
        }

        return 100.0;
    }

    /**
     * The cheapest matching fixed route for a trip, preferring routes that
     * target the requested vehicle type.
     */
    public function fixedRouteFor(
        float $pickupLat,
        float $pickupLng,
        float $dropoffLat,
        float $dropoffLng,
        int $vehicleTypeId,
    ): ?TaxiFixedRoute {
        return TaxiFixedRoute::query()
            ->active()
            ->where(fn ($query) => $query
                ->whereNull('vehicle_type_id')
                ->orWhere('vehicle_type_id', $vehicleTypeId))
            ->orderByRaw('case when vehicle_type_id is null then 1 else 0 end')
            ->orderBy('fare')
            ->orderBy('sort_order')
            ->get()
            ->first(fn (TaxiFixedRoute $route) => $route->matches(
                $pickupLat,
                $pickupLng,
                $dropoffLat,
                $dropoffLng,
            ));
    }

    /**
     * Demand is open requests near the pickup; supply is dispatchable drivers
     * of the same vehicle type. The multiplier is clamped for rider
     * protection and rounded to two decimals.
     */
    public function surgeMultiplier(
        float $pickupLat,
        float $pickupLng,
        TaxiVehicleType $type,
    ): float {
        if (! (bool) config('atutu.taxi.surge_enabled', true)) {
            return 1.0;
        }

        $radius = max(0.5, (float) config('atutu.taxi.surge_radius_km', 5));
        $supply = $this->availableDriverCount($pickupLat, $pickupLng, $radius, $type->id);
        $demand = $this->openRequestCount($pickupLat, $pickupLng, $radius, $type->id);

        $minimum = max(1.0, (float) config('atutu.taxi.surge_min_multiplier', 1.0));
        $maximum = max($minimum, (float) config('atutu.taxi.surge_max_multiplier', 2.0));

        if ($demand <= 0 || $supply >= $demand) {
            return $minimum;
        }

        $snapshot = $supply <= 0 ? $maximum : 1 + min(1.0, ($demand / $supply - 1) * 0.25);

        return round(min($maximum, max($minimum, $snapshot)), 2);
    }

    public function platformFee(int $fare, TaxiVehicleType $type): int
    {
        return max(0, (int) round($fare * $type->platformFeeBps() / 10000));
    }

    public function roundUp(int $amount, ?int $step = null): int
    {
        $step = max(1, $step ?? (int) config('atutu.taxi.rounding_step', 50));

        return (int) (ceil($amount / $step) * $step);
    }

    /**
     * Night surcharge applies to the fare portion when the pickup falls in
     * the configured overnight window.
     */
    public function nightSurcharge(int $farePortion, TaxiVehicleType $type, ?CarbonInterface $at = null): int
    {
        if ($farePortion <= 0 || ! (bool) config('atutu.taxi.night.enabled', true)) {
            return 0;
        }

        $bps = $type->nightSurchargeBps();

        if ($bps <= 0 || ! $this->isNight($at ?? now())) {
            return 0;
        }

        return $this->roundUp((int) round($farePortion * $bps / 10000));
    }

    /**
     * Peak-hour surcharge mirrors the night rule but shares the platform
     * window. Vehicle types may override the rate.
     */
    public function peakSurcharge(int $farePortion, TaxiVehicleType $type, ?CarbonInterface $at = null): int
    {
        if ($farePortion <= 0 || ! (bool) config('atutu.taxi.peak.enabled', false)) {
            return 0;
        }

        $bps = $type->peakSurchargeBps();

        if ($bps <= 0 || ! $this->isPeak($at ?? now())) {
            return 0;
        }

        return $this->roundUp((int) round($farePortion * $bps / 10000));
    }

    public function weatherSurcharge(int $farePortion): int
    {
        $bps = max(0, (int) config('atutu.taxi.weather_surcharge_bps', 0));

        if ($bps <= 0 || $farePortion <= 0) {
            return 0;
        }

        return $this->roundUp((int) round($farePortion * $bps / 10000));
    }

    public function isNight(CarbonInterface $at): bool
    {
        return $this->inTimeWindow($at, 'night', '22:00', '05:00');
    }

    public function isPeak(CarbonInterface $at): bool
    {
        return $this->inTimeWindow($at, 'peak', '17:00', '20:00');
    }

    private function inTimeWindow(
        CarbonInterface $at,
        string $window,
        string $defaultStart,
        string $defaultEnd,
    ): bool {
        $startsAt = (string) config('atutu.taxi.'.$window.'.starts_at', $defaultStart);
        $endsAt = (string) config('atutu.taxi.'.$window.'.ends_at', $defaultEnd);

        $start = Carbon::parse($at->toDateString().' '.$startsAt);
        $end = Carbon::parse($at->toDateString().' '.$endsAt);
        $moment = Carbon::parse($at);

        if ($end->lte($start)) {
            // Window crosses midnight, e.g. 22:00 - 05:00.
            return $moment->gte($start) || $moment->lt($end);
        }

        return $moment->gte($start) && $moment->lt($end);
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function fareRange(int $total, string $fareMode): array
    {
        if (in_array($fareMode, [
            TaxiVehicleType::MODE_FIXED,
            TaxiVehicleType::MODE_NEGOTIATED,
            TaxiVehicleType::MODE_ROUTE,
        ], true)) {
            return [$total, $total];
        }

        $bps = max(0, (int) config('atutu.taxi.fare_range_bps', 0));
        $delta = (int) round($total * $bps / 10000);

        return [max(0, $total - $delta), $total + $delta];
    }

    public function destinationMatches(
        TaxiDriver $driver,
        float $dropoffLat,
        float $dropoffLng,
    ): bool {
        if (! $driver->hasActiveDestination()) {
            return true;
        }

        $radius = max(0.5, (float) config('atutu.taxi.destination_filter_radius_km', 3));

        return $this->roadDistanceKm(
            (float) $driver->destination_lat,
            (float) $driver->destination_lng,
            $dropoffLat,
            $dropoffLng,
        ) <= $radius;
    }

    private function availableDriverCount(
        float $lat,
        float $lng,
        float $radius,
        int $vehicleTypeId,
    ): int {
        [$minLat, $maxLat, $minLng, $maxLng] = $this->bounds($lat, $lng, $radius);

        return TaxiDriver::query()
            ->dispatchable()
            ->recentlyLocated()
            ->where('vehicle_type_id', $vehicleTypeId)
            ->whereBetween('current_lat', [$minLat, $maxLat])
            ->whereBetween('current_lng', [$minLng, $maxLng])
            ->limit(500)
            ->get(['id', 'current_lat', 'current_lng'])
            ->filter(fn (TaxiDriver $driver) => $this->distanceKm(
                $lat,
                $lng,
                (float) $driver->current_lat,
                (float) $driver->current_lng,
            ) <= $radius)
            ->count();
    }

    private function openRequestCount(
        float $lat,
        float $lng,
        float $radius,
        int $vehicleTypeId,
    ): int {
        [$minLat, $maxLat, $minLng, $maxLng] = $this->bounds($lat, $lng, $radius);

        return TaxiRide::query()
            ->where('status', TaxiRide::STATUS_SEARCHING)
            ->where('vehicle_type_id', $vehicleTypeId)
            ->where('search_expires_at', '>', now())
            ->whereBetween('pickup_lat', [$minLat, $maxLat])
            ->whereBetween('pickup_lng', [$minLng, $maxLng])
            ->limit(500)
            ->get(['id', 'pickup_lat', 'pickup_lng'])
            ->filter(fn (TaxiRide $ride) => $this->distanceKm(
                $lat,
                $lng,
                (float) $ride->pickup_lat,
                (float) $ride->pickup_lng,
            ) <= $radius)
            ->count();
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public function bounds(float $lat, float $lng, float $radiusKm): array
    {
        $latDelta = $radiusKm / 111.0;
        $lngDelta = $radiusKm / max(1.0, 111.0 * cos(deg2rad($lat)));

        return [$lat - $latDelta, $lat + $latDelta, $lng - $lngDelta, $lng + $lngDelta];
    }
}
