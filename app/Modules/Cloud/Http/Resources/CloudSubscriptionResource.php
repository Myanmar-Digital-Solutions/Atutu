<?php

namespace App\Modules\Cloud\Http\Resources;

use App\Modules\Cloud\Models\CloudSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CloudSubscription
 */
class CloudSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'gigabytes' => (int) $this->gigabytes,
            'billing_cycle' => $this->billing_cycle,
            'period_days' => (int) $this->period_days,
            'price_paid' => (int) $this->price_paid,
            'base_price' => (int) $this->base_price,
            'discount_amount' => (int) $this->discount_amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'grace_ends_at' => $this->grace_ends_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'renewed_at' => $this->renewed_at?->toIso8601String(),
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'auto_renew' => (bool) $this->auto_renew,
            'is_comped' => (bool) $this->is_comped,
            'renewal_count' => (int) $this->renewal_count,
            'is_current' => $this->isCurrent(),
            'in_grace' => $this->isInGrace(),
            'days_remaining' => $this->daysRemaining(),
            'plan' => $this->whenLoaded('plan', fn () => $this->plan === null ? null : [
                'id' => (int) $this->plan->id,
                'slug' => $this->plan->slug,
                'name' => $this->plan->name,
                'badge' => $this->plan->badge,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
