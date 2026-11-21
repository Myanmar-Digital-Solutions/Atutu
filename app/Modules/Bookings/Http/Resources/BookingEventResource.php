<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingEvent
 */
class BookingEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ticketTypes = $this->whenLoaded('ticketTypes');
        $fromPrice = $this->relationLoaded('ticketTypes') && $this->ticketTypes->isNotEmpty()
            ? (int) $this->ticketTypes->min('price')
            : null;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'cover_image_url' => $this->cover_image_url,
            'images' => $this->images ?? [],
            'venue_name' => $this->venue_name,
            'address' => $this->address,
            'city' => $this->city,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'timezone' => $this->timezone,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'doors_open_at' => optional($this->doors_open_at)->toIso8601String(),
            'organizer_name' => $this->organizer_name,
            'status' => $this->status,
            'sales_start_at' => optional($this->sales_start_at)->toIso8601String(),
            'sales_end_at' => optional($this->sales_end_at)->toIso8601String(),
            'currency' => (string) $this->currency,
            'is_featured' => (bool) $this->is_featured,
            'age_limit' => (int) $this->age_limit,
            'terms' => $this->terms,
            'sales_open' => $this->salesOpen(),
            'has_ended' => $this->hasEnded(),
            /*
             * Enough to put a LIVE badge on a card and open the right screen, with no
             * playback address in it — that is the per-viewer /live call's job, since
             * this resource is also served to people who have not bought anything.
             */
            'live' => $this->hasLiveStream() ? [
                'state' => $this->liveState(),
                'access' => $this->live_access ?? BookingEvent::LIVE_ACCESS_FREE,
                'broadcaster' => $this->broadcaster_name,
                'starts_at' => optional($this->live_starts_at ?? $this->starts_at)->toIso8601String(),
                'ends_at' => optional($this->live_ends_at ?? $this->ends_at)->toIso8601String(),
                'chat_enabled' => (bool) $this->live_chat_enabled,
            ] : null,
            'from_price' => $fromPrice,
            'ticket_types' => BookingTicketTypeResource::collection($ticketTypes),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
