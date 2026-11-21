<?php

namespace App\Modules\Delivery\Http\Resources;

use App\Modules\Delivery\Models\DeliveryStop;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DeliveryStop */
class DeliveryStopResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            'name' => $this->name,
            'phone' => $this->phone,
            'address' => $this->address,
            'latitude' => $this->lat,
            'longitude' => $this->lng,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'is_departed' => $this->isDeparted(),
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'departed_at' => $this->departed_at?->toIso8601String(),
        ];
    }
}
