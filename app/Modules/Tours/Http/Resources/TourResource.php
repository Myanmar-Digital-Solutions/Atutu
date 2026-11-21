<?php

namespace App\Modules\Tours\Http\Resources;

use App\Modules\Tours\Models\Tour;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tour
 */
class TourResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'description' => $this->description,
            'category' => $this->category,
            'city' => $this->city,
            'meeting_point' => $this->meeting_point,
            'duration_minutes' => (int) $this->duration_minutes,
            'includes' => $this->includes ?? [],
            'excludes' => $this->excludes ?? [],
            'images' => $this->images ?? [],
            'cover_image_url' => $this->cover_image_url,
            'base_price' => (int) $this->base_price,
            'currency' => (string) $this->currency,
            'min_participants' => (int) $this->min_participants,
            'max_participants' => (int) $this->max_participants,
            'operator_name' => $this->operator_name,
            'is_featured' => (bool) $this->is_featured,
            'upcoming_departures_count' => $this->whenCounted('upcoming_departures_count'),
            'departures' => TourDepartureResource::collection($this->whenLoaded('departures')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
