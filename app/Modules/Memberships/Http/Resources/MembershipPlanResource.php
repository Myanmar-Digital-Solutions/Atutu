<?php

namespace App\Modules\Memberships\Http\Resources;

use App\Modules\Memberships\Models\MembershipPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MembershipPlan
 */
class MembershipPlanResource extends JsonResource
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
            'price' => $this->monthlyPrice(),
            'monthly_price' => $this->monthlyPrice(),
            'yearly_price' => $this->yearlyPrice(),
            'yearly_base_price' => $this->yearlyBasePrice(),
            'yearly_discount_percent' => $this->yearlyDiscountPercent(),
            'yearly_savings' => $this->yearlySavings(),
            'yearly_effective_monthly_price' => $this->yearlyEffectiveMonthlyPrice(),
            'yearly_free_months' => $this->yearlyFreeMonths(),
            'billing_cycles' => [
                [
                    'cycle' => MembershipPlan::CYCLE_MONTHLY,
                    'label' => 'Monthly',
                    'price' => $this->monthlyPrice(),
                    'price_per_month' => $this->monthlyPrice(),
                    'duration_days' => $this->durationForCycle(MembershipPlan::CYCLE_MONTHLY),
                    'discount_percent' => 0,
                    'savings' => 0,
                ],
                [
                    'cycle' => MembershipPlan::CYCLE_YEARLY,
                    'label' => 'Yearly',
                    'price' => $this->yearlyPrice(),
                    'price_per_month' => $this->yearlyEffectiveMonthlyPrice(),
                    'duration_days' => $this->durationForCycle(MembershipPlan::CYCLE_YEARLY),
                    'discount_percent' => $this->yearlyDiscountPercent(),
                    'savings' => $this->yearlySavings(),
                    'free_months' => $this->yearlyFreeMonths(),
                ],
            ],
            'currency' => $this->currency,
            'duration_days' => $this->duration_days,
            'trial_days' => $this->trialDays(),
            'has_trial' => $this->hasTrial(),
            'discount_percent' => $this->discount_percent,
            'min_spend_for_discount' => $this->minSpendForDiscount(),
            'max_discount_amount' => $this->maxDiscountAmount(),
            'tier_level' => $this->tierLevel(),
            'is_featured' => $this->isFeatured(),
            'free_shipping' => $this->free_shipping,
            'points_multiplier' => $this->points_multiplier,
            'perks' => $this->perks ?? [],
            'is_active' => $this->is_active,
        ];
    }
}
