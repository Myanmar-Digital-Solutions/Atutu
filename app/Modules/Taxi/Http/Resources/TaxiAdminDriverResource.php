<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiDriver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiDriver */
class TaxiAdminDriverResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'username' => $this->user->username,
                'phone' => $this->user->phone,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'status' => $this->status,
            'online' => (bool) $this->online,
            'vehicle_type' => $this->whenLoaded(
                'vehicleType',
                fn () => $this->vehicleType === null
                    ? null
                    : new TaxiVehicleTypeResource($this->vehicleType),
            ),
            'vehicle' => [
                'make' => $this->vehicle_make,
                'model' => $this->vehicle_model,
                'color' => $this->vehicle_color,
                'year' => $this->vehicle_year,
                'plate_number' => $this->plate_number,
            ],
            'license' => [
                'number' => $this->license_number,
                'expiry' => optional($this->license_expiry)->toDateString(),
                'nrc_number' => $this->nrc_number,
                'service_area' => $this->service_area,
            ],
            'rating' => (float) $this->rating_avg,
            'ratings_count' => (int) $this->ratings_count,
            'completed_rides' => (int) $this->completed_rides,
            'cancelled_rides' => (int) $this->cancelled_rides,
            'location' => $this->coordinates() === null ? null : [
                ...$this->coordinates(),
                'heading' => $this->heading,
                'accuracy' => $this->accuracy,
                'updated_at' => optional($this->location_updated_at)->toIso8601String(),
            ],
            'destination' => $this->destination(),
            'status_timeline' => [
                'approved_at' => optional($this->approved_at)->toIso8601String(),
                'rejected_at' => optional($this->rejected_at)->toIso8601String(),
                'suspended_at' => optional($this->suspended_at)->toIso8601String(),
                'rejection_reason' => $this->rejection_reason,
            ],
            'stats' => $this->when(
                isset($this->resource->stats),
                fn () => $this->resource->stats,
            ),
            'earnings' => [
                'rides' => $this->when(
                    isset($this->resource->rides_count),
                    fn () => (int) $this->resource->rides_count,
                ),
                'gross' => $this->when(
                    isset($this->resource->gross_total),
                    fn () => (int) $this->resource->gross_total,
                ),
                'net' => $this->when(
                    isset($this->resource->net_total),
                    fn () => (int) $this->resource->net_total,
                ),
            ],
            'last_ride_at' => $this->when(
                isset($this->resource->last_ride_at),
                fn () => $this->resource->last_ride_at === null
                    ? null
                    : (string) $this->resource->last_ride_at,
            ),
        ];
    }
}
