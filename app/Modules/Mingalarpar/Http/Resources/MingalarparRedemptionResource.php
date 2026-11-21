<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MingalarparRedemption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MingalarparRedemption
 */
class MingalarparRedemptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'is_voided' => $this->isVoided(),
            'card_id' => $this->card_id,
            'card_number' => $this->card?->card_number,
            'member_name' => $this->user?->displayName(),
            'tier_key' => $this->tier_key,
            'tier_name' => $this->tier_name,
            'business' => $this->business === null
                ? null
                : [
                    'id' => $this->business->id,
                    'name' => $this->business->name,
                    'slug' => $this->business->slug,
                    'logo_url' => $this->business->logo_url,
                    'category' => $this->business->category,
                ],
            'bill_amount' => $this->bill_amount,
            'base_discount_percent' => $this->base_discount_percent,
            'bonus_discount_percent' => $this->bonus_discount_percent,
            'discount_percent' => $this->discount_percent,
            'discount_amount' => $this->discount_amount,
            'final_amount' => $this->final_amount,
            'note' => $this->note,
            'redeemed_at' => optional($this->redeemed_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'void_reason' => $this->void_reason,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
