<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MingalarparCard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MingalarparCard
 */
class MingalarparCardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $daysRemaining = 0;

        if ($this->expires_at !== null && $this->expires_at->isFuture()) {
            $daysRemaining = max(0, (int) now()->startOfDay()->diffInDays(
                $this->expires_at->copy()->startOfDay(),
                false,
            ));
        }

        return [
            'id' => $this->id,
            'card_number' => $this->card_number,
            'status' => $this->status,
            'is_active' => $this->isCurrent(),
            'price_paid' => $this->price_paid,
            'currency' => $this->currency,
            'granted' => $this->granted_by !== null,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'days_remaining' => $daysRemaining,
            'last_redeemed_at' => optional($this->last_redeemed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'tier' => $this->whenLoaded(
                'tier',
                fn () => $this->tier === null
                    ? null
                    : (new MingalarparTierResource($this->tier))->resolve($request),
            ),
            'offer' => $this->whenLoaded(
                'offer',
                fn () => $this->offer === null
                    ? null
                    : (new MingalarparOfferResource($this->offer))->resolve($request),
            ),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
