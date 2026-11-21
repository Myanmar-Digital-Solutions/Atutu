<?php

namespace App\Modules\Savings\Http\Resources;

use App\Modules\Savings\Models\SavingsAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SavingsAccount */
class SavingsAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $projectedInterest = $this->projectedMaturityInterest();
        $daysRemaining = $this->maturity_at !== null && $this->maturity_at->isFuture()
            ? (int) ceil(now()->diffInSeconds($this->maturity_at) / 86400)
            : 0;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'status' => $this->status,
            'currency' => $this->currency,
            'plan' => $this->whenLoaded('plan', fn () => new SavingsPlanResource($this->plan)),
            'principal' => $this->principal,
            'interest_accrued' => $this->interest_accrued,
            'interest_paid' => $this->interest_paid,
            'total_deposited' => $this->total_deposited,
            'balance' => $this->balance(),
            'projected_interest' => $projectedInterest,
            'projected_maturity_amount' => $this->isFlexi()
                ? $this->balance()
                : $this->principal + $projectedInterest,
            'is_flexi' => $this->isFlexi(),
            'is_matured' => $this->isMatured(),
            'can_deposit' => $this->isFlexi() && $this->isActive(),
            'can_withdraw' => ! $this->isClosed() && ($this->isFlexi() || $this->isMatured()),
            'days_remaining' => $daysRemaining,
            'opened_at' => optional($this->opened_at)->toIso8601String(),
            'maturity_at' => optional($this->maturity_at)->toIso8601String(),
            'last_accrued_at' => optional($this->last_accrued_at)->toIso8601String(),
            'closed_at' => optional($this->closed_at)->toIso8601String(),
            'transactions' => $this->whenLoaded(
                'transactions',
                fn () => SavingsTransactionResource::collection($this->transactions),
            ),
        ];
    }
}
