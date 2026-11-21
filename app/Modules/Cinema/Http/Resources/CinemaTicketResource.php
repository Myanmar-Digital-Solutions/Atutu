<?php

namespace App\Modules\Cinema\Http\Resources;

use App\Modules\Cinema\Models\CinemaTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CinemaTicket
 */
class CinemaTicketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'seat' => $this->seat,
            'seat_row' => $this->seat_row,
            'seat_number' => $this->seat_number,
            'attendee_name' => $this->attendee_name,
            'attendee_email' => $this->attendee_email,
            'status' => $this->status,
            'qr_payload' => 'atutu://cinema/ticket/'.$this->code,
            'checked_in_at' => optional($this->checked_in_at)->toIso8601String(),
            'issued_at' => optional($this->issued_at)->toIso8601String(),
            'showtime' => new CinemaShowtimeResource($this->whenLoaded('showtime')),
            'movie' => new CinemaMovieResource($this->whenLoaded('movie')),
        ];
    }
}
