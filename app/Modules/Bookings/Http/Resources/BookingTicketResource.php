<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingTicket
 */
class BookingTicketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status,
            'attendee_name' => $this->attendee_name,
            'attendee_email' => $this->attendee_email,
            'seat' => $this->seat,
            'checked_in_at' => optional($this->checked_in_at)->toIso8601String(),
            'issued_at' => optional($this->issued_at)->toIso8601String(),
            'ticket_type' => new BookingTicketTypeResource($this->whenLoaded('ticketType')),
            'event' => new BookingEventResource($this->whenLoaded('event')),
        ];
    }
}
