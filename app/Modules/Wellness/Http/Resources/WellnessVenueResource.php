<?php

namespace App\Modules\Wellness\Http\Resources;

use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WellnessVenue
 */
class WellnessVenueResource extends JsonResource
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
            'phone' => $this->phone,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'images' => $this->images ?? [],
            'cover_image_url' => $this->cover_image_url,
            'open_time' => $this->open_time,
            'close_time' => $this->close_time,
            'currency' => (string) $this->currency,
            'is_featured' => (bool) $this->is_featured,
            'services' => $this->whenLoaded('services', fn () => $this->services->map(fn ($service): array => [
                'id' => $service->id,
                'name' => $service->name,
                'type' => $service->type,
                'description' => $service->description,
                'duration_minutes' => (int) $service->duration_minutes,
                'price' => (int) $service->price,
                'capacity' => (int) $service->capacity,
            ])->values()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
