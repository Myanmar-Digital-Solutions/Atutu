<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Services\SavingsService;

/**
 * A financier puts spare cash to work: open a savings account, or top the
 * flexible one up.
 *
 * The debit already happens inside the savings service, so the outcome reports
 * no amount — the engine only supplied the affordability check through
 * estimateCost().
 */
class ParkSavings extends SimActivity
{
    public function __construct(private readonly SavingsService $savings) {}

    public function key(): string
    {
        return 'finance.save';
    }

    public function title(): string
    {
        return 'park money in savings';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'savings';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['financier'];
    }

    public function minutes(): int
    {
        return 45;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::GROWTH => 8];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .9, 'industrious' => .6];
    }

    public function hours(): array
    {
        return [[9, 17]];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        $plans = $this->savings->plans();

        if ($plans->isEmpty()) {
            return 0;
        }

        $spare = intdiv(max(0, (int) $ctx->money->remaining($citizen, $ctx->now)) * 2, 5);
        $rounded = intdiv($spare, 50000) * 50000;

        return min($rounded, 500000);
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Books are balanced for today.';
        }

        if ($this->savings->plans()->isEmpty()) {
            return 'No savings plan is offered.';
        }

        if ($this->estimateCost($citizen, $ctx) <= 0) {
            return 'No spare cash worth parking.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        if ($citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No account.');
        }

        $plan = $ctx->rng->pick('plan', $this->savings->plans()->all());

        if ($plan === null) {
            return ActivityOutcome::skipped($this->title(), 'No savings plan is offered.');
        }

        $amount = $this->estimateCost($citizen, $ctx);

        if ($amount < (int) $plan->min_amount) {
            return ActivityOutcome::skipped($this->title(), 'Spare cash is below the plan minimum.');
        }

        $flexi = $citizen->user === null
            ? collect()
            : $this->savings->accounts($citizen->user)->whereIn('status', [SavingsAccount::STATUS_ACTIVE]);

        $account = $flexi->first(fn (SavingsAccount $candidate): bool => $candidate->isFlexi() && (int) $candidate->savings_plan_id === (int) $plan->id);

        if ($account !== null) {
            $maximum = $plan->max_amount;

            if ($maximum !== null && $account->principal + $amount > (int) $maximum) {
                $amount = (int) $maximum - (int) $account->principal;
            }

            if ($amount < (int) $plan->min_amount) {
                return ActivityOutcome::skipped($this->title(), 'That account is already at its ceiling.');
            }

            $account = $this->savings->deposit($citizen->user, $account, $amount);
            $verb = 'topped up';
        } else {
            $account = $this->savings->open($citizen->user, $plan, $amount);
            $verb = 'opened';
        }

        return ActivityOutcome::acted(
            title: $verb.' a '.$plan->name.' account',
            entityType: SavingsAccount::class,
            entityId: $account->id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'plan' => $plan->name,
                'amount' => $amount,
                'number' => $account->number,
            ],
        );
    }
}
