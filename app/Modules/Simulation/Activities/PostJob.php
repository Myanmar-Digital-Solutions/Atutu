<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\PersonaCatalog;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;

/**
 * A business citizen putting a vacancy on the real Jobs board.
 *
 * This is the other half of `work.apply`: without somebody advertising, job-hunting
 * would be citizens shouting into an empty street. The posting fee leaves the
 * employer's wallet through the ordinary charge, so advertising costs the town money
 * it has to earn back by hiring.
 */
class PostJob extends SimActivity
{
    public function __construct(private readonly JobBoardService $board) {}

    public function key(): string
    {
        return 'biz.post_job';
    }

    public function title(): string
    {
        return 'advertise a vacancy';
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
        return 40;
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
        return [Needs::GROWTH => 16, Needs::SOCIAL => 12];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .9, 'frugal' => .6];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(0, $this->board->postingFee());
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ((string) $citizen->personaValue('account_type') !== User::ACCOUNT_TYPE_BUSINESS) {
            return 'Only someone running a business advertises openings.';
        }

        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already advertised something today.';
        }

        if ($this->openPostings($citizen) >= 2) {
            return 'Already has two vacancies out.';
        }

        return $this->salary($citizen) > $ctx->money->spendable($citizen)
            ? 'Cannot commit to another salary.'
            : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        if ($citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Their account is gone.');
        }

        $trade = (string) $citizen->personaValue('occupation', 'hand');
        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $salary = $this->salary($citizen);

        $posting = $this->board->create($citizen->user, [
            'company' => $citizen->user->displayName().' & Co',
            'title' => 'Wanted: '.$trade.' in '.$area,
            'category' => PersonaCatalog::jobCategoryFor((string) $citizen->personaValue('hire_profession', 'other')),
            'location' => $area.', Yangon',
            'employment_type' => $ctx->rng->pick('employment_type', [
                JobPosting::TYPE_FULL_TIME,
                JobPosting::TYPE_PART_TIME,
                JobPosting::TYPE_CONTRACT,
            ]),
            'workplace_type' => JobPosting::WORKPLACE_ONSITE,
            'seniority_level' => JobPosting::SENIORITY_MID_SENIOR,
            'description' => $citizen->user->displayName().' is looking for a '.$trade
                .' to join us in '.$area.'. Pay is negotiated in '
                .Money::label((string) config('atutu.jobs.currency', 'MMK'))
                .' and work starts as soon as someone reliable turns up.',
            'requirements' => 'Turns up on time, has done this work before, can be reached on Atutu.',
            'skills' => [$trade, $area],
            'salary_min' => $salary,
            'salary_max' => (int) round($salary * 1.35),
            'is_remote' => false,
        ]);

        $citizen->putAsset('last_posting_id', $posting->id);

        return ActivityOutcome::acted(
            title: 'advertised a vacancy',
            amount: -(int) $posting->fee_paid,
            entityType: JobPosting::class,
            entityId: $posting->id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: ['subject' => $posting->title, 'fee_paid' => (int) $posting->fee_paid],
        );
    }

    private function openPostings(SimCitizen $citizen): int
    {
        return $citizen->user === null
            ? 0
            : JobPosting::query()
                ->where('user_id', $citizen->user_id)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count();
    }

    private function salary(SimCitizen $citizen): int
    {
        $min = (int) config('atutu.simulation.money.salary_min', 180000);

        return max($min, intdiv((int) $citizen->personaValue('salary', $min), 2));
    }
}
