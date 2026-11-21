<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiDriver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiDriver */
class TaxiDriverResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isOwner = $viewer !== null && (int) $viewer->id === (int) $this->user_id;
        $isAdmin = $viewer !== null && method_exists($viewer, 'isAdmin') && $viewer->isAdmin();

        $payload = [
            'id' => $this->id,
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
            ]),
            'status' => $this->status,
            'online' => (bool) $this->online,
            'vehicle_type' => $this->whenLoaded(
                'vehicleType',
                fn () => new TaxiVehicleTypeResource($this->vehicleType),
            ),
            'vehicle' => [
                'make' => $this->vehicle_make,
                'model' => $this->vehicle_model,
                'color' => $this->vehicle_color,
                'year' => $this->vehicle_year,
                'plate_number' => $this->plate_number,
            ],
            'rating' => (float) $this->rating_avg,
            'ratings_count' => $this->ratings_count,
            'completed_rides' => $this->completed_rides,
            'cancelled_rides' => $this->cancelled_rides,
            'location' => $this->coordinates() === null ? null : [
                ...$this->coordinates(),
                'heading' => $this->heading,
                'updated_at' => optional($this->location_updated_at)->toIso8601String(),
            ],
            'service_area' => $this->service_area,
            'approved_at' => optional($this->approved_at)->toIso8601String(),
        ];

        if ($isOwner || $isAdmin) {
            $payload['destination'] = $this->destination();
            $payload['private'] = [
                'license_number' => $this->license_number,
                'license_expiry' => optional($this->license_expiry)->toDateString(),
                'nrc_number' => $this->nrc_number,
                'rejection_reason' => $this->rejection_reason,
                'suspended_at' => optional($this->suspended_at)->toIso8601String(),
            ];
        }

        return $payload;
    }
}
