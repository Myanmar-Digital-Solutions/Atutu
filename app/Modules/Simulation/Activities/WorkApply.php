<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * Job-hunting: the ordinary response to an empty wallet.
 *
 * Applications only ever go to vacancies another simulated citizen advertised, so
 * no real employer receives a résumé from someone who does not exist. Getting to
 * the interview costs energy and hope; the money arrives later, through a hire.
 */
class WorkApply extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly JobBoardService $board) {}

    public function key(): string
    {
        return 'work.apply';
    }

    public function title(): string
    {
        return 'look for work';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'jobs';
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[8, 18]];
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 18, Needs::GROWTH => 10];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .7, 'curious' => .8];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(0, (int) $citizen->personaValue('salary', 0));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Already sent two applications today.';
        }

        return $this->target($citizen, $ctx) === null ? 'No open vacancy they can apply for.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $posting = $this->target($citizen, $ctx);

        if ($posting === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The vacancy closed before they applied.');
        }

        $application = $this->board->apply(
            $citizen->user,
            $posting,
            $this->coverLetter($citizen, $posting),
            null,
            null,
            ['via' => JobApplication::VIA_PROFILE],
        );

        $citizen->bumpStat('applications');

        return ActivityOutcome::acted(
            title: 'applied for a job',
            entityType: JobPosting::class,
            entityId: $posting->id,
            counterpartyUserId: (int) $posting->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -4],
            metadata: [
                'subject' => $posting->title,
                'company' => $posting->company,
                'application_id' => $application->id,
            ],
        );
    }

    /**
     * The newest dozen vacancies from neighbours, then a deterministic pick, so
     * `blocked()` and `perform()` agree on who gets the application.
     */
    private function target(SimCitizen $citizen, SimContext $ctx): ?JobPosting
    {
        if ($citizen->user === null || $this->neighbours($ctx) === []) {
            return null;
        }

        $ids = JobPosting::query()
            ->where('is_active', true)
            ->where('resume_required', false)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('user_id', $this->neighbours($ctx))
            ->where('user_id', '!=', $citizen->user_id)
            ->whereDoesntHave('applications', fn ($query) => $query->where('user_id', $citizen->user_id))
            ->orderByDesc('id')
            ->limit(12)
            ->pluck('id')
            ->all();

        $id = $ctx->rng->pick('apply:'.$citizen->id, $ids);

        return $id === null ? null : JobPosting::query()->find($id);
    }

    private function coverLetter(SimCitizen $citizen, JobPosting $posting): string
    {
        $name = (string) $citizen->personaValue('display_name', 'A neighbour');
        $trade = (string) $citizen->personaValue('occupation', 'work');
        $years = (int) $citizen->personaValue('age', 30) - 18;

        return $name.' — '.$trade.'. I have been working around '
            .$citizen->personaValue('home_area', 'Yangon').' for about '.max(1, intdiv($years, 3))
            .' years and I am keen on the '.$posting->title.' role.';
    }
}
