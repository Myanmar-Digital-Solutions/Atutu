<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Models\SimEmployment;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;

/**
 * The job this citizen holds, paid one worked day at a time.
 *
 * Salaries mint nothing: an employer citizen pays a worker citizen out of their own
 * wallet through the ordinary transfer, so a town can only ever circulate the money
 * it was seeded with and `ledger:verify` stays flat. An employer who cannot make
 * payroll does not pay that day, which is what a real business does and the reason
 * job-hunting exists.
 */
class WorkShift extends SimActivity
{
    public function __construct(private readonly WalletService $wallets) {}

    public function key(): string
    {
        return 'work.shift';
    }

    public function title(): string
    {
        return 'go to work';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'simulation';
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 480;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 16, Needs::GROWTH => 8, Needs::SOCIAL => 5];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => 1.0, 'punctual' => .5];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(0, intdiv($this->monthlySalary($citizen), 22));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already worked today\'s shift.';
        }

        $job = $citizen->employment;

        if ($job === null) {
            return 'Has no job to go to.';
        }

        if (! $job->worksOn($ctx->weekday())) {
            return 'Is not rostered on a '.$ctx->now->format('l').'.';
        }

        if (! $job->isWithinShift($ctx->now)) {
            [$from, $to] = $job->shiftHours();

            return sprintf('Their shift runs %02d:00-%02d:00.', $from, $to);
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $job = $citizen->employment;

        if ($job === null) {
            return ActivityOutcome::skipped($this->title(), 'Their job ended.');
        }

        $burn = max(5, (int) ($job->work_burn ?: 12));
        $gross = $job->dailyWage();
        $employer = $job->employer;

        if ($employer?->user === null || $citizen->user === null) {
            return ActivityOutcome::acted(
                title: 'worked for themselves',
                durationMinutes: $this->minutes(),
                satisfied: $this->satisfies() + $this->fatigue($burn),
                metadata: ['subject' => (string) $citizen->personaValue('occupation', 'their own work')],
            );
        }

        if ($gross <= 0 || $ctx->money->spendable($employer) < $gross) {
            return ActivityOutcome::skipped(
                $this->title(),
                $employer->user->displayName().' cannot make payroll today.',
                ['subject' => $job->job_title],
            );
        }

        $this->wallets->transferBetween(
            $employer->user,
            $citizen->user,
            $gross,
            WalletTransaction::REASON_TRANSFER_OUT,
            WalletTransaction::REASON_TRANSFER_IN,
            $job,
            'Wages: '.$job->job_title,
            'Day wages: '.$job->job_title,
            ['source' => 'simulation', 'sim_employment_id' => $job->id],
            ['source' => 'simulation', 'sim_employment_id' => $job->id],
        );

        $job->forceFill(['last_paid_at' => $ctx->now])->save();
        $citizen->putAsset('employer_citizen_id', $job->employer_citizen_id);

        return ActivityOutcome::acted(
            title: 'worked a shift',
            amount: $gross,
            entityType: SimEmployment::class,
            entityId: $job->id,
            counterpartyUserId: $employer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + $this->fatigue($burn),
            metadata: [
                'subject' => (string) $job->job_title,
                'employer' => $employer->user->displayName(),
                'wage_cycle' => $job->pay_cycle,
            ],
        );
    }

    /**
     * A day on the tools costs energy and an appetite, which is what makes the next
     * meal and the evening rest matter.
     *
     * @return array<string, float>
     */
    private function fatigue(int $burn): array
    {
        return [Needs::ENERGY => -$burn, Needs::HUNGER => -intdiv($burn, 2)];
    }

    private function monthlySalary(SimCitizen $citizen): int
    {
        return (int) $citizen->employment?->salary ?: (int) $citizen->personaValue('salary', 0);
    }
}
