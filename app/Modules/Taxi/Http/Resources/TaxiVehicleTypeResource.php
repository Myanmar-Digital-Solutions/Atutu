<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiVehicleType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiVehicleType */
class TaxiVehicleTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'capacity' => $this->capacity,
            'currency' => $this->currency,
            'base_fare' => $this->base_fare,
            'per_km_fare' => $this->per_km_fare,
            'per_minute_fare' => $this->per_minute_fare,
            'minimum_fare' => $this->minimum_fare,
            'cancellation_fee' => $this->cancellation_fee,
            'waiting_per_minute' => $this->waiting_per_minute,
            'luggage_fee' => (int) $this->luggage_fee,
            'night_surcharge_percent' => round($this->nightSurchargeBps() / 100, 2),
            'fare_modes' => $this->fareModes(),
            'default_fare_mode' => $this->defaultFareMode(),
            'platform_fee_percent' => round($this->platformFeeBps() / 100, 2),
        ];
    }
}
