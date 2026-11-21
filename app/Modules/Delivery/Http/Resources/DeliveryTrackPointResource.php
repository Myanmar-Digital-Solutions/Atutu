<?php

namespace App\Modules\Delivery\Http\Resources;

use App\Modules\Delivery\Models\DeliveryTrackPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DeliveryTrackPoint */
class DeliveryTrackPointResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'accuracy' => $this->accuracy,
            'heading' => $this->heading,
            'speed_kph' => $this->speed_kph,
            'recorded_at' => $this->recorded_at?->toIso8601String(),
        ];
    }
}
