<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MingalarparTier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MingalarparTier
 */
class MingalarparTierResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'rank' => $this->rank,
            'color' => $this->color,
            'discount_percent' => $this->discount_percent,
            'max_discount' => $this->max_discount,
            'min_spend' => $this->min_spend,
            'monthly_usage_limit' => $this->monthly_usage_limit,
            'yearly_price' => $this->yearly_price,
            'currency' => $this->currency,
            'perks' => $this->perks ?? [],
            'is_active' => $this->is_active,
        ];
    }
}
