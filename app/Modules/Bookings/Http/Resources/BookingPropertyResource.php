<?php

namespace App\Modules\Bookings\Http\Resources;

use App\Modules\Bookings\Models\BookingProperty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingProperty
 */
class BookingPropertyResource extends JsonResource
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
            'type' => $this->type,
            'description' => $this->description,
            'address' => $this->address,
            'city' => $this->city,
            'area' => $this->area,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'amenities' => $this->amenities ?? [],
            'images' => $this->images ?? [],
            'cover_image_url' => $this->cover_image_url,
            'check_in_time' => $this->check_in_time,
            'check_out_time' => $this->check_out_time,
            'cancellation_policy' => $this->cancellation_policy,
            'cancellation_terms' => $this->cancellationTerms(),
            'rating' => (float) $this->rating_avg,
            'reviews_count' => (int) $this->reviews_count,
            'min_price' => (int) $this->min_price,
            'currency' => (string) $this->currency,
            'is_featured' => (bool) $this->is_featured,
            'room_types' => BookingRoomTypeResource::collection($this->whenLoaded('roomTypes')),
            'room_types_count' => $this->whenCounted('roomTypes'),
            'reviews' => BookingStayReviewResource::collection($this->whenLoaded('reviews')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
