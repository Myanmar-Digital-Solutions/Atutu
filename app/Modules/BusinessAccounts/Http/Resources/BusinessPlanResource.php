<?php

namespace App\Modules\BusinessAccounts\Http\Resources;

use App\Modules\BusinessAccounts\Models\BusinessPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessPlan
 */
class BusinessPlanResource extends JsonResource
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
            'max_products' => $this->max_products,
            'broadcast_monthly_limit' => $this->broadcast_monthly_limit,
            'verified_badge' => $this->verified_badge,
            'analytics' => $this->analytics,
            'channel_slots' => $this->channel_slots,
            'perks' => $this->perks ?? [],
            'position' => $this->position,
            'is_active' => $this->is_active,
        ];
    }
}
