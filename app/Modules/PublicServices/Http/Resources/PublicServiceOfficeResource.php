<?php

namespace App\Modules\PublicServices\Http\Resources;

use App\Modules\PublicServices\Models\PublicServiceOffice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PublicServiceOffice */
class PublicServiceOfficeResource extends JsonResource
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
            'name_myanmar' => $this->name_myanmar,
            'address' => $this->address,
            'township' => $this->township,
            'city' => $this->city,
            'phone' => $this->phone,
            'opening_hours' => $this->opening_hours,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'services_count' => (int) ($this->services_count ?? 0),
        ];
    }
}
