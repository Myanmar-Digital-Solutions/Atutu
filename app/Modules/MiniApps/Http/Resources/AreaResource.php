<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\Area;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Area
 */
class AreaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'city' => $this->city,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'image_url' => $this->image_url,
            'business_count' => isset($this->businesses_count)
                ? (int) $this->businesses_count
                : null,
            'restaurant_count' => isset($this->restaurant_count)
                ? (int) $this->restaurant_count
                : null,
        ];
    }
}
