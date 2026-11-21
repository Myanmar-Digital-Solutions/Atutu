<?php

namespace App\Modules\Dining\Http\Resources;

use App\Modules\Dining\Models\DiningVenue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiningVenue
 */
class DiningVenueResource extends JsonResource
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
            'cuisine' => $this->cuisine,
            'description' => $this->description,
            'address' => $this->address,
            'city' => $this->city,
            'area' => $this->area,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'phone' => $this->phone,
            'price_level' => (int) $this->price_level,
            'opening_hours' => $this->opening_hours ?? [],
            'amenities' => $this->amenities ?? [],
            'images' => $this->images ?? [],
            'cover_image_url' => $this->cover_image_url,
            'rating' => round((float) $this->rating_avg, 2),
            'reviews_count' => (int) $this->reviews_count,
            'deposit_amount' => (int) $this->deposit_amount,
            'currency' => (string) $this->currency,
            'is_featured' => (bool) $this->is_featured,
            'tables' => $this->whenLoaded('tables', fn () => $this->tables->map(fn ($table): array => [
                'id' => $table->id,
                'name' => $table->name,
                'capacity' => (int) $table->capacity,
                'area' => $table->area,
            ])->values()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
