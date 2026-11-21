<?php

namespace App\Modules\Tours\Http\Resources;

use App\Modules\Tours\Models\TourDeparture;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TourDeparture
 */
class TourDepartureResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'capacity' => (int) $this->capacity,
            'participants' => (int) $this->participants,
            'seats_remaining' => $this->seatsRemaining(),
            'price' => $this->priceFor(),
            'status' => $this->status,
            'is_on_sale' => $this->isOnSale(),
        ];
    }
}
