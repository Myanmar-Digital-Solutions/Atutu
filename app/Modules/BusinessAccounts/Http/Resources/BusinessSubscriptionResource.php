<?php

namespace App\Modules\BusinessAccounts\Http\Resources;

use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessSubscription
 */
class BusinessSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'business_plan_id' => $this->business_plan_id,
            'status' => $this->status,
            'price_paid' => $this->price_paid,
            'currency' => $this->currency,
            'auto_renew' => (bool) $this->auto_renew,
            'renewal_count' => (int) $this->renewal_count,
            'renewal_failures' => (int) $this->renewal_failures,
            'proration_credit' => (int) $this->proration_credit,
            'days_remaining' => $this->daysRemaining(),
            'renewed_at' => optional($this->renewed_at)->toIso8601String(),
            'plan' => $this->whenLoaded(
                'plan',
                fn () => $this->plan === null
                    ? null
                    : (new BusinessPlanResource($this->plan))->resolve($request),
            ),
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'is_active' => $this->isCurrent(),
            'is_cancelled' => $this->isCancelled(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
