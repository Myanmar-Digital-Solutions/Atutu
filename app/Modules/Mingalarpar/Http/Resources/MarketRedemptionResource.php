<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MarketRedemptionEvent;
use App\Modules\Mingalarpar\Support\MarketBillProofStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketRedemption
 */
class MarketRedemptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $proofs = app(MarketBillProofStorage::class);

        return [
            'reference' => $this->reference,
            'status' => $this->status,
            'tier_key' => $this->tier_key,
            'tier_name' => $this->tier_name,
            'sequence' => $this->sequence,
            'bill_amount' => $this->bill_amount,
            'bill_proof_url' => $proofs->url($this->bill_proof_path),
            'bill_submitted_at' => optional($this->bill_submitted_at)->toIso8601String(),
            'bill_reviewed_at' => optional($this->bill_reviewed_at)->toIso8601String(),
            'bill_review_note' => $this->bill_review_note,
            'discount_amount' => $this->discount_amount,
            'final_amount' => $this->final_amount,
            'currency' => $this->currency,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'is_expired' => $this->isExpired(),
            'validated_at' => optional($this->validated_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'void_reason' => $this->void_reason,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'coupon' => $this->whenLoaded(
                'coupon',
                fn () => $this->coupon === null
                    ? null
                    : [
                        'code' => $this->coupon->code,
                        'status' => $this->coupon->status,
                        'expires_at' => optional($this->coupon->expires_at)->toIso8601String(),
                        'used_at' => optional($this->coupon->used_at)->toIso8601String(),
                    ],
            ),
            'offer' => $this->whenLoaded(
                'offer',
                fn () => $this->offer === null
                    ? null
                    : (new MarketOfferResource($this->offer))->resolve($request),
            ),
            'merchant' => $this->whenLoaded(
                'merchant',
                fn () => $this->merchant === null
                    ? null
                    : (new MarketMerchantResource($this->merchant))->resolve($request),
            ),
            'location' => $this->whenLoaded(
                'location',
                fn () => $this->location === null
                    ? null
                    : (new MarketLocationResource($this->location))->resolve($request),
            ),
            'events' => $this->whenLoaded(
                'events',
                fn () => $this->events
                    ->map(fn (MarketRedemptionEvent $event) => [
                        'event' => $event->event,
                        'metadata' => $event->metadata,
                        'created_at' => optional($event->created_at)->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
            ),
        ];
    }
}
