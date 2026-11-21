<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingTicketOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingTicketOrder
 */
class BookingTicketOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'quantity' => $this->relationLoaded('tickets') ? $this->tickets->count() : (int) $this->tickets()->count(),
            'subtotal' => (int) $this->subtotal,
            'service_fee' => (int) $this->service_fee,
            'total' => (int) $this->total,
            'currency' => (string) $this->currency,
            'refund_amount' => (int) $this->refund_amount,
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'event' => new BookingEventResource($this->whenLoaded('event')),
            'tickets' => BookingTicketResource::collection($this->whenLoaded('tickets')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
