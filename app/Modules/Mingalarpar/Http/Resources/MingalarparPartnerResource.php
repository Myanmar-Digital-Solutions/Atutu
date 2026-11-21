<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MingalarparPartner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MingalarparPartner
 */
class MingalarparPartnerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $business = $this->business;
        $area = $business?->area;

        return [
            'id' => $this->id,
            'business_id' => $this->business_id,
            'status' => $this->status,
            'is_active' => $this->is_active,
            'is_usable' => $this->isUsable(),
            'tier_discounts' => $this->tier_discounts ?? [],
            'max_discount' => $this->max_discount,
            'min_spend' => $this->min_spend,
            'monthly_limit_per_user' => $this->monthly_limit_per_user,
            'daily_limit_per_user' => $this->daily_limit_per_user,
            'note' => $this->note,
            'joined_at' => optional($this->joined_at)->toIso8601String(),
            'business' => $business === null
                ? null
                : [
                    'id' => $business->id,
                    'name' => $business->name,
                    'slug' => $business->slug,
                    'category' => $business->category,
                    'description' => $business->description,
                    'address' => $business->address,
                    'logo_url' => $business->logo_url,
                    'cover_url' => $business->cover_url,
                    'rating' => $business->rating,
                    'price_level' => $business->price_level,
                    'area' => $area === null
                        ? null
                        : [
                            'id' => $area->id,
                            'name' => $area->name,
                            'city' => $area->city,
                        ],
                ],
        ];
    }
}
