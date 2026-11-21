<?php

namespace App\Modules\BusinessAccounts\Http\Resources;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessAddon
 */
class BusinessAddonResource extends JsonResource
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
            'description' => $this->description,
            'price' => $this->price,
            'currency' => $this->currency,
            'duration_days' => $this->duration_days,
            'effect_key' => $this->effect_key,
            'effect_value' => $this->effect_value,
            'perks' => $this->perks ?? [],
            'position' => $this->position,
            'is_active' => $this->is_active,
        ];
    }
}
