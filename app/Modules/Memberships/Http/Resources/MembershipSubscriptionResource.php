<?php

namespace App\Modules\Memberships\Http\Resources;

use App\Modules\Memberships\Models\MembershipSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MembershipSubscription
 */
class MembershipSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'billing_cycle' => $this->billing_cycle,
            'is_yearly' => $this->isYearly(),
            'period_days' => $this->period_days,
            'price_paid' => $this->price_paid,
            'base_price' => $this->base_price,
            'discount_amount' => $this->discount_amount,
            'currency' => $this->currency,
            'plan' => $this->whenLoaded(
                'plan',
                fn () => $this->plan === null
                    ? null
                    : (new MembershipPlanResource($this->plan))->resolve($request),
            ),
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'is_active' => $this->isCurrent(),
            'is_trial' => $this->isTrial(),
            'trial_ends_at' => optional($this->trial_ends_at)->toIso8601String(),
            'auto_renew' => (bool) $this->auto_renew,
            'renewal_count' => (int) $this->renewal_count,
            'grace_ends_at' => optional($this->grace_ends_at)->toIso8601String(),
            'is_comped' => (bool) $this->is_comped,
            'refunded_at' => optional($this->refunded_at)->toIso8601String(),
            'days_remaining' => $this->daysRemaining(),
            'proration_credit' => (int) $this->proration_credit,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
