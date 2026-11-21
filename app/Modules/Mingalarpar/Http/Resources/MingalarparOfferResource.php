<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MingalarparOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MingalarparOffer
 */
class MingalarparOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sold = (int) ($this->cards_count ?? 0);
        $remaining = $this->quota === null ? null : max(0, (int) $this->quota - $sold);
        $userActive = (int) ($this->user_active_cards_count ?? 0);
        $available = $remaining !== 0
            && ($this->per_user_limit === null || $userActive < (int) $this->per_user_limit);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'kind' => $this->kind,
            'is_standard' => $this->isStandard(),
            'is_seasonal' => $this->isSeasonal(),
            'is_promotional' => $this->isPromotional(),
            'price' => $this->price,
            'currency' => $this->currency,
            'duration_days' => $this->duration_days,
            'bonus_discount_percent' => $this->bonus_discount_percent,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'quota' => $this->quota,
            'sold_count' => $sold,
            'remaining' => $remaining,
            'per_user_limit' => $this->per_user_limit,
            'user_active_cards_count' => $userActive,
            'image_url' => $this->image_url,
            'terms' => $this->terms,
            'position' => $this->position,
            'is_active' => $this->is_active,
            'is_available' => $available,
            'tier' => $this->whenLoaded(
                'tier',
                fn () => $this->tier === null
                    ? null
                    : (new MingalarparTierResource($this->tier))->resolve($request),
            ),
        ];
    }
}
