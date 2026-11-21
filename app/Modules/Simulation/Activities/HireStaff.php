<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Models\SimEmployment;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Users\Models\User;

/**
 * The moment a vacancy becomes a salary.
 *
 * The Jobs pipeline is real — an application moves to `hired` through the same
 * service an employer drags it through — and the employment that follows is the
 * simulation's own record, because the wage is paid shift by shift out of this
 * citizen's wallet and no module outside the town needs to know about it.
 */
class HireStaff extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly JobBoardService $board) {}

    public function key(): string
    {
        return 'biz.hire';
    }

    public function title(): string
    {
        return 'take on staff';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'jobs';
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[9, 18]];
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::SOCIAL => 14, Needs::GROWTH => 12];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .8, 'punctual' => .6];
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ((string) $citizen->personaValue('account_type') !== User::ACCOUNT_TYPE_BUSINESS) {
            return 'Has no business to staff.';
        }

        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already hired someone today.';
        }

        $application = $this->candidate($citizen, $ctx);

        if ($application === null) {
            return 'No one suitable has applied.';
        }

        return $this->salary($application) > $ctx->money->spendable($citizen)
            ? 'Cannot afford the wage they are asking for.'
            : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $application = $this->candidate($citizen, $ctx);

        if ($application === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The applicant took another job.');
        }

        $worker = SimCitizen::query()->with('user')->where('user_id', $application->user_id)->first();
        $posting = $application->job;

        if ($worker === null || $worker->user === null || $posting === null) {
            return ActivityOutcome::skipped($this->title(), 'The applicant is no longer in the town.');
        }

        if ($worker->employment !== null) {
            return ActivityOutcome::skipped($this->title(), $worker->user->displayName().' already has a job.');
        }

        $this->board->updateApplicationStatus($citizen->user, $application, JobApplication::STATUS_HIRED);

        $salary = $this->salary($application);
        $start = $ctx->rng->between('shift_start', 7, 10);

        $job = SimEmployment::query()->updateOrCreate(
            ['citizen_id' => $worker->id],
            [
                'employer_citizen_id' => $citizen->id,
                'job_title' => (string) $posting->title,
                'profession' => (string) $worker->personaValue('profession', 'general'),
                'salary' => $salary,
                'currency' => (string) config('atutu.wallet.currency', 'ATT'),
                'pay_cycle' => SimEmployment::PAY_MONTHLY,
                'work_days' => (array) $worker->routineValue('work_days', [1, 2, 3, 4, 5]),
                'shift_start' => sprintf('%02d:00', $start),
                'shift_end' => sprintf('%02d:00', min(22, $start + 8)),
                'work_burn' => $ctx->rng->between('burn', 10, 22),
                'last_paid_at' => null,
                'started_at' => $ctx->now,
                'status' => SimEmployment::STATUS_ACTIVE,
            ],
        );

        $citizen->bumpStat('hires');

        return ActivityOutcome::acted(
            title: 'hired someone',
            entityType: SimEmployment::class,
            entityId: $job->id,
            counterpartyUserId: $worker->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => (string) $posting->title,
                'worker' => $worker->user->displayName(),
                'monthly_salary' => $salary,
            ],
        );
    }

    /**
     * An application from someone in the town, picked deterministically.
     */
    private function candidate(SimCitizen $citizen, SimContext $ctx): ?JobApplication
    {
        $neighbours = $this->neighbours($ctx);

        if ($neighbours === []) {
            return null;
        }

        $applications = JobApplication::query()
            ->with('job')
            ->whereIn('status', [
                JobApplication::STATUS_SUBMITTED,
                JobApplication::STATUS_REVIEWING,
                JobApplication::STATUS_SHORTLISTED,
                JobApplication::STATUS_INTERVIEWED,
            ])
            ->whereIn('user_id', $neighbours)
            ->where('user_id', '!=', $citizen->user_id)
            ->whereHas('job', fn ($query) => $query->where('user_id', $citizen->user_id))
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $index = $ctx->rng->between('pick', 0, max(0, $applications->count() - 1));

        return $applications->get($index);
    }

    private function salary(JobApplication $application): int
    {
        $min = (int) $application->job?->salary_min;
        $floor = (int) config('atutu.simulation.money.salary_min', 180000);

        return max($floor, $min);
    }
}
