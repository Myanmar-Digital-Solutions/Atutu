<?php

namespace App\Modules\Savings\Http\Resources;

use App\Modules\Savings\Models\SavingsPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SavingsPlan */
class SavingsPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'type' => $this->type,
            'term_days' => $this->term_days,
            'term_label' => $this->termLabel(),
            'interest_bps' => $this->interest_bps,
            'interest_rate' => round($this->interest_bps / 100, 2),
            'interest_basis' => $this->interest_basis,
            'min_amount' => $this->min_amount,
            'max_amount' => $this->max_amount,
            'currency' => $this->currency,
            'allow_early_withdrawal' => $this->allow_early_withdrawal,
            'is_active' => $this->is_active,
        ];
    }

    private function termLabel(): string
    {
        if ($this->type === SavingsPlan::TYPE_FLEXI || $this->term_days === 0) {
            return 'Flexible';
        }

        $days = $this->term_days;

        if ($days % 365 === 0) {
            $years = intdiv($days, 365);

            return $years.' '.($years === 1 ? 'Year' : 'Years');
        }

        if ($days % 30 === 0) {
            $months = intdiv($days, 30);

            return $months.' '.($months === 1 ? 'Month' : 'Months');
        }

        if ($days % 7 === 0) {
            $weeks = intdiv($days, 7);

            return $weeks.' '.($weeks === 1 ? 'Week' : 'Weeks');
        }

        return $days.' '.($days === 1 ? 'Day' : 'Days');
    }
}
