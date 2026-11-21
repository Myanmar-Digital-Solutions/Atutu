<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideTrackPoint;
use App\Modules\Taxi\Models\TaxiVehicleType;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns driver GPS breadcrumbs into a kilometre meter.
 *
 * Only points recorded while the ride is in progress count towards the fare.
 * Jitter, poor-accuracy fixes and impossible jumps are ignored so a parked
 * car does not burn fare and a bad fix does not add phantom kilometres.
 */
class TaxiMeterService
{
    public function __construct(private readonly TaxiPricingService $pricing) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.taxi.meter.enabled', true);
    }

    /**
     * Seed the odometer at the pickup point when the trip starts.
     */
    public function start(TaxiRide $ride, TaxiDriver $driver): TaxiRideTrackPoint
    {
        $locationIsFresh = $driver->location_updated_at !== null
            && $driver->location_updated_at->gte(
                now()->subMinutes(max(1, (int) config('atutu.taxi.driver_location_ttl_minutes', 10))),
            );

        $lat = $locationIsFresh && $driver->current_lat !== null
            ? (float) $driver->current_lat
            : (float) $ride->pickup_lat;
        $lng = $locationIsFresh && $driver->current_lng !== null
            ? (float) $driver->current_lng
            : (float) $ride->pickup_lng;

        $point = TaxiRideTrackPoint::query()->firstOrCreate(
            ['ride_id' => $ride->id, 'sequence' => 1],
            [
                'driver_id' => $driver->id,
                'latitude' => $lat,
                'longitude' => $lng,
                'heading' => $driver->heading,
                'accuracy' => $driver->accuracy,
                'segment_km' => 0,
                'cumulative_km' => 0,
                'recorded_at' => now(),
            ],
        );

        $ride->forceFill([
            'actual_distance_km' => 0,
            'tracked_points' => max(1, (int) TaxiRideTrackPoint::query()
                ->where('ride_id', $ride->id)
                ->count()),
        ])->save();

        return $point;
    }

    /**
     * Record one breadcrumb. Returns null when the fix is unusable.
     *
     * @param  array{latitude: float, longitude: float, heading?: float|null, speed_kph?: float|null, accuracy?: float|null, recorded_at?: string|null}  $data
     */
    public function record(TaxiRide $ride, TaxiDriver $driver, array $data): ?TaxiRideTrackPoint
    {
        if (! $this->enabled() || $ride->status !== TaxiRide::STATUS_IN_PROGRESS) {
            return null;
        }

        $lat = (float) ($data['latitude'] ?? 0);
        $lng = (float) ($data['longitude'] ?? 0);

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return null;
        }

        $accuracy = isset($data['accuracy']) ? (float) $data['accuracy'] : null;
        $maxAccuracy = max(1.0, (float) config('atutu.taxi.meter.max_accuracy_meters', 100));

        if ($accuracy !== null && $accuracy > $maxAccuracy) {
            return null;
        }

        $recordedAt = isset($data['recorded_at']) && $data['recorded_at'] !== null
            ? Carbon::parse($data['recorded_at'])
            : now();

        if ($recordedAt->isFuture()) {
            $recordedAt = now();
        }

        return DB::transaction(function () use ($ride, $driver, $lat, $lng, $accuracy, $data, $recordedAt): ?TaxiRideTrackPoint {
            /** @var TaxiRide $locked */
            $locked = TaxiRide::query()->lockForUpdate()->findOrFail($ride->id);

            if ($locked->status !== TaxiRide::STATUS_IN_PROGRESS) {
                return null;
            }

            /** @var TaxiRideTrackPoint|null $last */
            $last = TaxiRideTrackPoint::query()
                ->where('ride_id', $locked->id)
                ->orderByDesc('sequence')
                ->first();

            if ($last !== null && $recordedAt->lt($last->recorded_at)) {
                return null;
            }

            $segmentKm = 0.0;
            $impliedSpeed = null;

            if ($last !== null) {
                $meters = $this->pricing->distanceKm(
                    (float) $last->latitude,
                    (float) $last->longitude,
                    $lat,
                    $lng,
                ) * 1000;

                if ($meters < max(1.0, (float) config('atutu.taxi.meter.min_segment_meters', 15))) {
                    return null;
                }

                $seconds = $last->recorded_at->diffInSeconds($recordedAt, false);
                $seconds = $seconds > 0 ? (float) $seconds : 0.0;
                $maxSpeed = max(20.0, (float) config('atutu.taxi.meter.max_speed_kmh', 160));
                $impliedSpeed = $seconds > 0 ? ($meters / 1000) / ($seconds / 3600) : null;

                if ($impliedSpeed !== null && $impliedSpeed > $maxSpeed) {
                    return null;
                }

                $segmentKm = round($meters / 1000, 3);
            }

            $sequence = $last === null ? 1 : ((int) $last->sequence + 1);
            $cumulative = round((float) $locked->actual_distance_km + $segmentKm, 3);

            $point = TaxiRideTrackPoint::query()->create([
                'ride_id' => $locked->id,
                'driver_id' => $driver->id,
                'sequence' => $sequence,
                'latitude' => $lat,
                'longitude' => $lng,
                'heading' => isset($data['heading']) ? (float) $data['heading'] : null,
                'speed_kph' => isset($data['speed_kph']) ? (float) $data['speed_kph'] : $impliedSpeed,
                'accuracy' => $accuracy,
                'segment_km' => $segmentKm,
                'cumulative_km' => $cumulative,
                'recorded_at' => $recordedAt,
            ]);

            $locked->forceFill([
                'actual_distance_km' => $cumulative,
                'tracked_points' => $sequence,
            ])->save();

            return $point;
        });
    }

    /**
     * Record a buffered batch from the driver app.
     *
     * @param  array<int, array<string, mixed>>  $points
     * @return array{accepted: int, ignored: int}
     */
    public function recordMany(TaxiRide $ride, TaxiDriver $driver, array $points): array
    {
        $accepted = 0;
        $ignored = 0;

        foreach ($points as $point) {
            if ($this->record($ride, $driver, $point) !== null) {
                $accepted++;
            } else {
                $ignored++;
            }
        }

        return ['accepted' => $accepted, 'ignored' => $ignored];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(
        TaxiRide $ride,
        ?TaxiVehicleType $type = null,
        ?CarbonInterface $at = null,
    ): array {
        $type ??= $ride->vehicleType()->first();

        $distance = round(max(0, (float) $ride->actual_distance_km), 3);
        $end = $at ?? $ride->completed_at ?? now();
        $elapsed = $ride->started_at === null
            ? 0
            : max(0, (int) $ride->started_at->diffInSeconds($end));
        $minutes = $elapsed > 0 ? max(1, (int) ceil($elapsed / 60)) : 0;

        $averageSpeed = $elapsed > 0 ? round($distance / ($elapsed / 3600), 1) : 0.0;

        $mode = $ride->fareMode();
        $waitingMinutes = $this->waitingMinutes($ride, $end);
        $base = (int) $ride->base_fare;
        $distanceFare = $type === null
            ? 0
            : $this->pricing->distanceFareFor(
                $type,
                $distance,
                $mode === TaxiVehicleType::MODE_KILOMETRE ? $type->kilometreFare() : null,
            );
        $timeFare = $type === null ? 0 : $minutes * (int) $type->per_minute_fare;
        $waitingFare = $type === null ? 0 : $waitingMinutes * (int) $type->waiting_per_minute;
        $surge = max(1.0, (float) ($ride->surge_multiplier ?: 1.0));
        $minimumAdjustment = 0;
        $capAdjustment = 0;
        // Night, peak, weather and luggage surcharges are locked at booking
        // time and ride along with the fare portion.
        $surcharges = (int) $ride->night_surcharge
            + (int) $ride->peak_surcharge
            + (int) $ride->weather_surcharge
            + (int) $ride->luggage_fee;

        if ($mode === TaxiVehicleType::MODE_KILOMETRE) {
            $timeFare = 0;
            $subtotal = (int) round($distanceFare * $surge);
            $minimumAdjustment = $type === null
                ? 0
                : max(0, (int) $type->minimum_fare - ($subtotal + $waitingFare));
            [$farePortion, $capAdjustment] = $type === null
                ? [$subtotal + $minimumAdjustment, 0]
                : $this->pricing->applyFareCap($subtotal + $minimumAdjustment, $type);
            $total = $this->pricing->roundUp($farePortion + $waitingFare) + $surcharges;
        } elseif (in_array($mode, [
            TaxiVehicleType::MODE_FIXED,
            TaxiVehicleType::MODE_ROUTE,
            TaxiVehicleType::MODE_NEGOTIATED,
        ], true)) {
            // Locked fares do not drift with traffic or waiting time.
            $waitingFare = 0;
            $timeFare = $mode === TaxiVehicleType::MODE_FIXED ? $timeFare : 0;
            $total = $this->lockedFare($ride);
        } else {
            $subtotal = (int) round(($base + $distanceFare + $timeFare) * $surge);
            $minimumAdjustment = $type === null
                ? 0
                : max(0, (int) $type->minimum_fare - ($subtotal + $waitingFare));
            [$farePortion, $capAdjustment] = $type === null
                ? [$subtotal + $minimumAdjustment, 0]
                : $this->pricing->applyFareCap($subtotal + $minimumAdjustment, $type);
            $total = $this->pricing->roundUp($farePortion + $waitingFare) + $surcharges;
        }

        return [
            'fare_mode' => $mode,
            'distance_km' => $distance,
            'estimated_distance_km' => (float) $ride->distance_km,
            'elapsed_seconds' => $elapsed,
            'duration_minutes' => $minutes,
            'estimated_duration_minutes' => (int) $ride->duration_minutes,
            'average_speed_kmh' => $averageSpeed,
            'tracked_points' => (int) $ride->tracked_points,
            'waiting_minutes' => $waitingMinutes,
            'currency' => (string) $ride->currency,
            'fare' => [
                'base' => $base,
                'distance' => $distanceFare,
                'time' => $timeFare,
                'waiting' => $waitingFare,
                'minimum_adjustment' => $minimumAdjustment,
                'cap_adjustment' => $capAdjustment,
                'surcharges' => $surcharges,
                'total' => $total,
            ],
        ];
    }

    private function lockedFare(TaxiRide $ride): int
    {
        return (int) ($ride->agreed_fare ?? $ride->estimated_fare);
    }

    /**
     * Decide the billable fare: measured GPS kilometres when the trip has
     * enough usable points, otherwise the quote estimate.
     *
     * @return array<string, mixed>
     */
    public function finalize(
        TaxiRide $ride,
        TaxiVehicleType $type,
        ?CarbonInterface $completedAt = null,
        int $tollFee = 0,
        int $parkingFee = 0,
    ): array {
        $completedAt ??= now();
        $mode = $ride->fareMode();
        $points = (int) $ride->tracked_points;
        $actual = round(max(0, (float) $ride->actual_distance_km), 3);
        $metered = $this->enabled()
            && $points >= max(1, (int) config('atutu.taxi.meter.min_points', 5))
            && $actual >= max(0.0, (float) config('atutu.taxi.meter.min_distance_km', 0.1));

        $elapsed = $ride->started_at === null
            ? 0
            : max(0, (int) $ride->started_at->diffInSeconds($completedAt));
        $actualMinutes = $elapsed > 0 ? max(1, (int) ceil($elapsed / 60)) : 0;

        $tollFee = max(0, $tollFee);
        $parkingFee = max(0, $parkingFee);
        $extras = $tollFee + $parkingFee;

        if (in_array($mode, [
            TaxiVehicleType::MODE_FIXED,
            TaxiVehicleType::MODE_ROUTE,
            TaxiVehicleType::MODE_NEGOTIATED,
        ], true)) {
            $fare = $this->lockedFare($ride);

            return [
                'fare_basis' => $mode,
                'actual_distance_km' => $points > 0 ? $actual : null,
                'actual_duration_minutes' => $points > 0 ? $actualMinutes : null,
                'distance_fare' => (int) $ride->distance_fare,
                'time_fare' => (int) $ride->time_fare,
                'waiting_fare' => 0,
                'minimum_adjustment' => 0,
                'fare_total' => $fare,
                'toll_fee' => $tollFee,
                'parking_fee' => $parkingFee,
                'extras_total' => $extras,
                'final_fare' => $fare + $extras,
            ];
        }

        if ($metered) {
            $snapshot = $this->snapshot($ride, $type, $completedAt);

            return [
                'fare_basis' => $mode === TaxiVehicleType::MODE_KILOMETRE ? 'kilometre' : 'metered',
                'actual_distance_km' => $snapshot['distance_km'],
                'actual_duration_minutes' => $snapshot['duration_minutes'],
                'distance_fare' => $snapshot['fare']['distance'],
                'time_fare' => $snapshot['fare']['time'],
                'waiting_fare' => $snapshot['fare']['waiting'],
                'minimum_adjustment' => $snapshot['fare']['minimum_adjustment'],
                'fare_total' => $snapshot['fare']['total'],
                'toll_fee' => $tollFee,
                'parking_fee' => $parkingFee,
                'extras_total' => $extras,
                'final_fare' => $snapshot['fare']['total'] + $extras,
            ];
        }

        $waitingFare = $this->waitingFare($ride, $type);
        $fareTotal = (int) $ride->estimated_fare + $waitingFare;

        return [
            'fare_basis' => 'estimate',
            'actual_distance_km' => $points > 0 ? $actual : null,
            'actual_duration_minutes' => $points > 0 ? $actualMinutes : null,
            'distance_fare' => (int) $ride->distance_fare,
            'time_fare' => (int) $ride->time_fare,
            'waiting_fare' => $waitingFare,
            'minimum_adjustment' => 0,
            'fare_total' => $fareTotal,
            'toll_fee' => $tollFee,
            'parking_fee' => $parkingFee,
            'extras_total' => $extras,
            'final_fare' => $fareTotal + $extras,
        ];
    }

    public function waitingFare(TaxiRide $ride, TaxiVehicleType $type): int
    {
        if (in_array($ride->fareMode(), [
            TaxiVehicleType::MODE_FIXED,
            TaxiVehicleType::MODE_ROUTE,
            TaxiVehicleType::MODE_NEGOTIATED,
        ], true)) {
            return 0;
        }

        return $this->waitingMinutes($ride) * (int) $type->waiting_per_minute;
    }

    public function waitingMinutes(TaxiRide $ride, ?CarbonInterface $at = null): int
    {
        if ($ride->arrived_at === null) {
            return 0;
        }

        $end = $ride->started_at ?? $at ?? now();
        $grace = max(0, (int) config('atutu.taxi.waiting_grace_minutes', 3));

        return max(0, (int) floor($ride->arrived_at->diffInMinutes($end)) - $grace);
    }
}
