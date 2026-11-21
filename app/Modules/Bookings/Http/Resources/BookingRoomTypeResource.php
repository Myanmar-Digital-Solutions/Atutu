<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingRoomType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingRoomType
 */
class BookingRoomTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'max_guests' => (int) $this->max_guests,
            'beds' => (int) $this->beds,
            'size_sqm' => $this->size_sqm !== null ? (int) $this->size_sqm : null,
            'base_price' => (int) $this->base_price,
            'total_units' => (int) $this->total_units,
            'amenities' => $this->amenities ?? [],
            'images' => $this->images ?? [],
            'is_active' => (bool) $this->is_active,
        ];
    }
}
