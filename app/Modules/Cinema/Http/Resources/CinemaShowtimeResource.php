<?php

namespace App\Modules\Cinema\Http\Resources;

use App\Modules\Cinema\Models\CinemaShowtime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CinemaShowtime
 */
class CinemaShowtimeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'screen_name' => $this->screen_name,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'sales_start_at' => optional($this->sales_start_at)->toIso8601String(),
            'sales_end_at' => optional($this->sales_end_at)->toIso8601String(),
            'base_price' => (int) $this->base_price,
            'currency' => (string) $this->currency,
            'total_seats' => (int) $this->total_seats,
            'seats_sold' => (int) $this->seats_sold,
            'seats_remaining' => $this->seatsRemaining(),
            'seats_available' => $this->seatsAvailable(),
            'seat_selection_required' => $this->hasSeatSelection(),
            'seat_layout' => $this->seat_layout,
            'is_sold_out' => $this->isSoldOut(),
            'can_join_waitlist' => $this->canAcceptWaitlist(),
            'status' => $this->status,
            'is_on_sale' => $this->isOnSale(),
            'has_ended' => $this->hasEnded(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'orders_count' => $this->whenCounted('orders'),
            'venue' => new CinemaVenueResource($this->whenLoaded('venue')),
            'movie' => new CinemaMovieResource($this->whenLoaded('movie')),
        ];
    }
}
