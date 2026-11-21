<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiFixedRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiFixedRoute */
class TaxiFixedRouteResource extends JsonResource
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
            'vehicle_type_id' => $this->vehicle_type_id,
            'pickup' => [
                'latitude' => (float) $this->pickup_lat,
                'longitude' => (float) $this->pickup_lng,
                'address' => $this->pickup_address,
                'radius_m' => (int) $this->pickup_radius_m,
            ],
            'dropoff' => [
                'latitude' => (float) $this->dropoff_lat,
                'longitude' => (float) $this->dropoff_lng,
                'address' => $this->dropoff_address,
                'radius_m' => (int) $this->dropoff_radius_m,
            ],
            'fare' => $this->fare,
            'currency' => $this->currency,
            'bidirectional' => (bool) $this->bidirectional,
            'is_active' => (bool) $this->is_active,
            'sort_order' => $this->sort_order,
        ];
    }
}
