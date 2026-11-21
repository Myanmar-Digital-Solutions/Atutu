<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * Doing the job and getting paid for it.
 *
 * The escrow a customer funded is held by the platform until somebody marks the
 * work done, so this activity walks the state machine the professional would walk by
 * hand — on the way, arrived, working, finished — and reads the payout back off the
 * invoice the module issued. The commission leg is the platform's, not the town's.
 */
class WorkGig extends SimActivity
{
    private const NEXT = [
        HireServiceRequest::STATUS_ASSIGNED => HireServiceRequest::STATUS_EN_ROUTE,
        HireServiceRequest::STATUS_EN_ROUTE => HireServiceRequest::STATUS_ARRIVED,
        HireServiceRequest::STATUS_ARRIVED => HireServiceRequest::STATUS_IN_PROGRESS,
        HireServiceRequest::STATUS_IN_PROGRESS => HireServiceRequest::STATUS_COMPLETED,
    ];

    public function __construct(private readonly HireMeService $hire) {}

    public function key(): string
    {
        return 'work.gig';
    }

    public function title(): string
    {
        return 'finish a gig';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'hire_me';
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 180;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 22, Needs::GROWTH => 6, Needs::SHELTER => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => 1.0, 'punctual' => .7];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[7, 20]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(12000, intdiv((int) $citizen->personaValue('salary', 240000), 6));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already has a job in hand today.';
        }

        return $this->job($citizen) === null ? 'No accepted job waiting for them.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $request = $this->job($citizen);

        if ($request === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The customer cancelled while they were on the way.');
        }

        $steps = 0;

        while (($next = self::NEXT[$request->status] ?? null) !== null && $steps < 4) {
            $request = $this->hire->transition($citizen->user, $request, $next);
            $steps++;
        }

        $request = $request->refresh()->load(['invoice', 'customer']);

        if ($request->status !== HireServiceRequest::STATUS_COMPLETED) {
            return ActivityOutcome::skipped($this->title(), 'The job is not finished yet.', ['subject' => $request->title]);
        }

        $payout = (int) ($request->invoice?->professional_payout ?? $request->agreed_amount ?? 0);

        $citizen->putAsset('gigs_done', (int) $citizen->asset('gigs_done', 0) + 1);

        return ActivityOutcome::acted(
            title: 'finished a gig',
            amount: $payout,
            entityType: HireServiceRequest::class,
            entityId: $request->id,
            counterpartyUserId: (int) $request->customer_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -18, Needs::HUNGER => -10],
            metadata: [
                'subject' => $request->title,
                'steps' => $steps,
                'commission' => (int) ($request->invoice?->platform_fee ?? 0),
            ],
        );
    }

    private function job(SimCitizen $citizen): ?HireServiceRequest
    {
        if ($citizen->user === null) {
            return null;
        }

        return HireServiceRequest::query()
            ->where('professional_id', $citizen->user_id)
            ->where('payment_timing', HireServiceRequest::PAYMENT_TIMING_ESCROW)
            ->whereIn('status', array_keys(self::NEXT))
            ->orderBy('id')
            ->first();
    }
}
