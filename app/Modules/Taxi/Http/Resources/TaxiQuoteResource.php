<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiQuote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiQuote */
class TaxiQuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'token' => $this->token,
            'payment_method' => $this->payment_method,
            'currency' => $this->currency,
            'ride_type' => $this->whenLoaded(
                'vehicleType',
                fn () => new TaxiVehicleTypeResource($this->vehicleType),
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
            'surge_multiplier' => (float) $this->surge_multiplier,
            'fare_mode' => $this->fareMode(),
            'fare_min' => $this->fare_min,
            'fare_max' => $this->fare_max,
            'stops' => collect($this->stopPoints())
                ->map(fn (array $stop, int $index) => ['sequence' => $index + 1, ...$stop])
                ->values()
                ->all(),
            'scheduled_at' => optional($this->scheduled_at)->toIso8601String(),
            'has_luggage' => (bool) $this->has_luggage,
            'preferences' => array_values(is_array($this->preferences) ? $this->preferences : []),
            'pickup_note' => $this->pickup_note,
            'promotion' => $this->promotion_code === null ? null : [
                'code' => $this->promotion_code,
                'discount' => (int) $this->discount_amount,
            ],
            'offered_fare' => $this->offered_fare,
            'fixed_route' => $this->whenLoaded(
                'fixedRoute',
                fn () => $this->fixedRoute === null ? null : new TaxiFixedRouteResource($this->fixedRoute),
            ),
            'fare' => [
                'base' => $this->base_fare,
                'distance' => $this->distance_fare,
                'time' => $this->time_fare,
                'minimum_adjustment' => $this->minimum_adjustment,
                'night_surcharge' => $this->night_surcharge,
                'peak_surcharge' => $this->peak_surcharge,
                'weather_surcharge' => $this->weather_surcharge,
                'luggage_fee' => $this->luggage_fee,
                'surcharge_total' => (int) $this->night_surcharge
                    + (int) $this->peak_surcharge
                    + (int) $this->weather_surcharge
                    + (int) $this->luggage_fee,
                'subtotal' => (int) $this->total_fare + (int) $this->discount_amount,
                'discount' => (int) $this->discount_amount,
                'total' => $this->total_fare,
            ],
            'expires_at' => $this->expires_at->toIso8601String(),
        ];
    }
}
