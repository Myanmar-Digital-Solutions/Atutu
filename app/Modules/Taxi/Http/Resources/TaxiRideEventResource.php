<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiRideEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiRideEvent */
class TaxiRideEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'message' => $this->message,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
