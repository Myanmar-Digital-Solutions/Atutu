<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingTicketType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingTicketType
 */
class BookingTicketTypeResource extends JsonResource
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
            'price' => (int) $this->price,
            'quantity_total' => (int) $this->quantity_total,
            'quantity_sold' => (int) $this->quantity_sold,
            'remaining' => $this->remaining(),
            'min_per_order' => (int) $this->min_per_order,
            'max_per_order' => (int) $this->max_per_order,
            'section' => $this->section,
            'sales_start_at' => optional($this->sales_start_at)->toIso8601String(),
            'sales_end_at' => optional($this->sales_end_at)->toIso8601String(),
            'is_active' => (bool) $this->is_active,
            'is_on_sale' => $this->isOnSale(),
        ];
    }
}
