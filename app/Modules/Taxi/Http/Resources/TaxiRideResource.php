<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Taxi\Services\TaxiMeterService;
use App\Modules\Taxi\Services\TaxiPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiRide */
class TaxiRideResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $driverUserId = $this->relationLoaded('driver') && $this->driver !== null
            ? (int) $this->driver->user_id
            : null;

        $isRider = $viewer !== null && (int) $viewer->id === (int) $this->rider_id;
        $isDriver = $viewer !== null && $driverUserId === (int) $viewer->id;

        $vehicleType = $this->relationLoaded('vehicleType') ? $this->vehicleType : null;
        $meterService = app(TaxiMeterService::class);
        $pricing = app(TaxiPricingService::class);

        $waitingMinutes = $meterService->waitingMinutes(
            $this->resource,
            $this->isCompleted() ? $this->completed_at : null,
        );

        $meter = null;

        if ($vehicleType !== null && $this->status === TaxiRide::STATUS_IN_PROGRESS) {
            $snapshot = $meterService->snapshot($this->resource, $vehicleType);

            $meter = [
                'live' => true,
                'fare_basis' => 'live',
                'distance_source' => (int) $this->tracked_points > 0 ? 'gps' : 'estimate',
                'distance_km' => $snapshot['distance_km'],
                'estimated_distance_km' => $snapshot['estimated_distance_km'],
                'duration_minutes' => $snapshot['duration_minutes'],
                'estimated_duration_minutes' => $snapshot['estimated_duration_minutes'],
                'elapsed_seconds' => $snapshot['elapsed_seconds'],
                'average_speed_kmh' => $snapshot['average_speed_kmh'],
                'tracked_points' => $snapshot['tracked_points'],
                'waiting_minutes' => $snapshot['waiting_minutes'],
                'fare' => $snapshot['fare'],
                'billed_total' => null,
                'distance_difference_km' => null,
                'fare_difference' => null,
                'currency' => $snapshot['currency'],
            ];
        } elseif ($this->status === TaxiRide::STATUS_COMPLETED) {
            $actual = $this->actual_distance_km !== null ? (float) $this->actual_distance_km : null;
            $elapsed = $this->started_at !== null && $this->completed_at !== null
                ? max(0, (int) $this->started_at->diffInSeconds($this->completed_at))
                : 0;
            $averageSpeed = $actual !== null && $elapsed > 0
                ? round($actual / ($elapsed / 3600), 1)
                : 0.0;

            $meter = [
                'live' => false,
                'fare_basis' => $this->fare_basis ?? 'estimate',
                'distance_source' => ($this->fare_basis ?? 'estimate') === 'metered' ? 'gps' : 'estimate',
                'distance_km' => $actual,
                'estimated_distance_km' => (float) $this->distance_km,
                'duration_minutes' => $this->actual_duration_minutes,
                'estimated_duration_minutes' => (int) $this->duration_minutes,
                'elapsed_seconds' => $elapsed,
                'average_speed_kmh' => $averageSpeed,
                'tracked_points' => (int) $this->tracked_points,
                'waiting_minutes' => $waitingMinutes,
                'fare' => [
                    'base' => (int) $this->base_fare,
                    'distance' => (int) $this->distance_fare,
                    'time' => (int) $this->time_fare,
                    'waiting' => (int) $this->waiting_fare,
                    'surcharges' => (int) $this->night_surcharge
                        + (int) $this->peak_surcharge
                        + (int) $this->weather_surcharge
                        + (int) $this->luggage_fee,
                    'extras' => (int) $this->toll_fee + (int) $this->parking_fee,
                    'total' => (int) $this->final_fare,
                ],
                'billed_total' => (int) $this->final_fare,
                'distance_difference_km' => $actual === null
                    ? null
                    : round($actual - (float) $this->distance_km, 3),
                'fare_difference' => (int) $this->final_fare - (int) $this->estimated_fare,
                'currency' => (string) $this->currency,
            ];
        }

        $eta = null;
        $driverModel = $this->relationLoaded('driver') ? $this->driver : null;

        if ($driverModel !== null && $driverModel->hasLocation()
            && in_array($this->status, [
                TaxiRide::STATUS_ASSIGNED,
                TaxiRide::STATUS_ARRIVED,
                TaxiRide::STATUS_IN_PROGRESS,
            ], true)) {
            $speed = max(5.0, (float) config('atutu.taxi.average_speed_kmh', 24));

            if ($this->status === TaxiRide::STATUS_IN_PROGRESS) {
                $remaining = $pricing->roadDistanceKm(
                    (float) $driverModel->current_lat,
                    (float) $driverModel->current_lng,
                    (float) $this->dropoff_lat,
                    (float) $this->dropoff_lng,
                );
                $travelled = max(0, (float) $this->actual_distance_km);
                $routeBase = $travelled + $remaining;

                $eta = [
                    'phase' => 'to_dropoff',
                    'trip_remaining_km' => $remaining,
                    'trip_remaining_minutes' => max(1, (int) ceil($remaining / $speed * 60)),
                    'progress_percent' => $routeBase > 0
                        ? (int) round(min(100, max(0, $travelled / $routeBase * 100)))
                        : 0,
                ];
            } else {
                $distance = $pricing->roadDistanceKm(
                    (float) $driverModel->current_lat,
                    (float) $driverModel->current_lng,
                    (float) $this->pickup_lat,
                    (float) $this->pickup_lng,
                );

                $eta = [
                    'phase' => 'to_pickup',
                    'pickup_distance_km' => $distance,
                    'pickup_eta_minutes' => max(1, (int) ceil($distance / $speed * 60)),
                    'progress_percent' => 0,
                ];
            }
        }

        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status,
            'payment_method' => $this->payment_method,
            'currency' => $this->currency,
            'my_role' => $isRider ? 'rider' : ($isDriver ? 'driver' : null),
            'can_cancel' => $isRider && in_array($this->status, [
                TaxiRide::STATUS_SCHEDULED,
                TaxiRide::STATUS_SEARCHING,
                TaxiRide::STATUS_ASSIGNED,
                TaxiRide::STATUS_ARRIVED,
            ], true),
            'can_rate' => $isRider
                && $this->status === TaxiRide::STATUS_COMPLETED
                && $this->rider_rated_at === null,
            'can_driver_rate' => $isDriver
                && $this->status === TaxiRide::STATUS_COMPLETED
                && $this->driver_rated_at === null,
            'can_tip' => $isRider
                && $this->status === TaxiRide::STATUS_COMPLETED
                && (int) $this->tip_amount === 0,
            'can_negotiate' => $isRider
                && $this->fareMode() === TaxiVehicleType::MODE_NEGOTIATED
                && $this->status === TaxiRide::STATUS_SEARCHING,
            'pickup_pin' => $isRider && $this->hasPickupPin() ? $this->pickup_pin : null,
            'pickup_pin_required' => $isDriver
                && $this->hasPickupPin()
                && (bool) config('atutu.taxi.pickup_pin.enabled', true),
            'pickup_verified_at' => optional($this->pickup_verified_at)->toIso8601String(),
            'preferences' => array_values(is_array($this->preferences) ? $this->preferences : []),
            'pickup_note' => $this->pickup_note,
            'promotion' => $this->promotion_code === null ? null : [
                'code' => $this->promotion_code,
                'discount' => (int) $this->discount_amount,
            ],
            'share' => $isRider ? [
                'token' => $this->share_token,
                'active' => $this->isShareActive(),
                'expires_at' => optional($this->share_expires_at)->toIso8601String(),
            ] : null,
            'ride_type' => $this->whenLoaded(
                'vehicleType',
                fn () => new TaxiVehicleTypeResource($this->vehicleType),
            ),
            'rider' => $this->whenLoaded('rider', fn () => [
                'id' => $this->rider->id,
                'name' => $this->rider->name,
                'username' => $this->rider->username,
                'avatar_url' => $this->rider->avatar_url,
                'rating' => null,
            ]),
            'driver' => $this->whenLoaded(
                'driver',
                fn () => $this->driver === null ? null : new TaxiDriverResource($this->driver),
            ),
            'pickup' => [
                'latitude' => (float) $this->pickup_lat,
                'longitude' => (float) $this->pickup_lng,
                'address' => $this->pickup_address,
            ],
            'dropoff' => [
                'latitude' => (float) $this->dropoff_lat,
                'longitude' => (float) $this->dropoff_lng,
                'address' => $this->dropoff_address,
            ],
            'distance_km' => (float) $this->distance_km,
            'duration_minutes' => $this->duration_minutes,
            'actual_distance_km' => $this->actual_distance_km !== null
                ? (float) $this->actual_distance_km
                : null,
            'actual_duration_minutes' => $this->actual_duration_minutes,
            'fare_basis' => $this->fare_basis ?? 'estimate',
            'fare_mode' => $this->fareMode(),
            'surge_multiplier' => (float) $this->surge_multiplier,
            'waiting_minutes' => $waitingMinutes,
            'meter' => $meter,
            'eta' => $eta,
            'stops' => $this->whenLoaded('stops', fn () => $this->stops->map(fn ($stop) => [
                'id' => $stop->id,
                'sequence' => $stop->sequence,
                'latitude' => (float) $stop->latitude,
                'longitude' => (float) $stop->longitude,
                'address' => $stop->address,
                'status' => $stop->status,
                'arrived_at' => optional($stop->arrived_at)->toIso8601String(),
                'completed_at' => optional($stop->completed_at)->toIso8601String(),
            ])->values()),
            'counters' => $this->whenLoaded(
                'counters',
                fn () => TaxiRideCounterResource::collection(
                    $this->counters->sortByDesc('id')->values(),
                ),
            ),
            'route' => $this->whenLoaded(
                'trackPoints',
                fn () => TaxiTrackPointResource::collection(
                    $this->trackPoints->sortBy('sequence')->values(),
                ),
            ),
            'fare' => [
                'base' => $this->base_fare,
                'distance' => $this->distance_fare,
                'time' => $this->time_fare,
                'waiting' => $this->waiting_fare,
                'night_surcharge' => $this->night_surcharge,
                'peak_surcharge' => $this->peak_surcharge,
                'weather_surcharge' => $this->weather_surcharge,
                'luggage_fee' => $this->luggage_fee,
                'toll_fee' => $this->toll_fee,
                'parking_fee' => $this->parking_fee,
                'surcharge_total' => $this->surcharge_total,
                'tip' => $this->tip_amount,
                'discount' => (int) $this->discount_amount,
                'subtotal' => $this->final_fare !== null
                    ? (int) $this->final_fare + (int) $this->discount_amount
                    : (int) $this->estimated_fare + (int) $this->discount_amount,
                'estimated' => $this->estimated_fare,
                'agreed' => $this->agreed_fare,
                'offered' => $this->offered_fare,
                'final' => $this->final_fare,
                'total' => $this->fare(),
                'platform_fee' => $this->platform_fee,
                'driver_earnings' => $this->driver_earnings,
                'cancellation' => $this->cancellation_fee,
                'range' => [
                    'min' => $this->fare_min,
                    'max' => $this->fare_max,
                ],
            ],
            'payment' => [
                'method' => $this->payment_method,
                'reference' => $this->payment_reference,
                'confirmed_at' => optional($this->payment_confirmed_at)->toIso8601String(),
            ],
            'notes' => $this->notes,
            'timeline' => [
                'requested_at' => optional($this->created_at)->toIso8601String(),
                'scheduled_at' => optional($this->scheduled_at)->toIso8601String(),
                'scheduled_dispatch_at' => optional($this->scheduled_dispatch_at)->toIso8601String(),
                'search_expires_at' => optional($this->search_expires_at)->toIso8601String(),
                'assigned_at' => optional($this->assigned_at)->toIso8601String(),
                'arrived_at' => optional($this->arrived_at)->toIso8601String(),
                'started_at' => optional($this->started_at)->toIso8601String(),
                'completed_at' => optional($this->completed_at)->toIso8601String(),
                'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            ],
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,
            'ratings' => [
                'rider' => $this->rider_rating,
                'driver' => $this->driver_rating,
                'rider_review' => $this->rider_review,
                'driver_review' => $this->driver_review,
            ],
            'events' => $this->whenLoaded(
                'events',
                fn () => TaxiRideEventResource::collection($this->events),
            ),
        ];
    }
}
