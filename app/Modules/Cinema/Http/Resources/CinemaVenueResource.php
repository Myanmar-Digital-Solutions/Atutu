<?php

namespace App\Modules\Cinema\Http\Resources;

use App\Modules\Cinema\Models\CinemaVenue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CinemaVenue
 */
class CinemaVenueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'address' => $this->address,
            'city' => $this->city,
            'phone' => $this->phone,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'images' => $this->images ?? [],
            'cover_image_url' => $this->cover_image_url,
            'amenities' => $this->amenities ?? [],
            'screen_count' => (int) $this->screen_count,
            'currency' => (string) $this->currency,
            'is_featured' => (bool) $this->is_featured,
            'upcoming_showtimes_count' => $this->whenCounted('upcoming_showtimes_count'),
            'showtimes' => CinemaShowtimeResource::collection($this->whenLoaded('showtimes')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
