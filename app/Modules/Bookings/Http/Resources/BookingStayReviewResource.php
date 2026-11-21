<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingStayReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingStayReview
 */
class BookingStayReviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rating' => (int) $this->rating,
            'cleanliness' => $this->cleanliness !== null ? (int) $this->cleanliness : null,
            'location' => $this->location !== null ? (int) $this->location : null,
            'service' => $this->service !== null ? (int) $this->service : null,
            'value' => $this->value !== null ? (int) $this->value : null,
            'comment' => $this->comment,
            'author' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'avatar_url' => $this->user->avatar_url,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
