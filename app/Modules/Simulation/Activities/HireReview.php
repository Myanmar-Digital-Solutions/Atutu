<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Services\HireReviewService;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * Rating the job that just finished.
 *
 * Small, and easy to skip past — which is exactly the trap: the platform will not let
 * a customer post or accept another job while a paid invoice sits unrated, so a town
 * that never reviews grinds to a halt. This activity is what keeps the HireMe loop
 * turning, and it feeds the professional's public rating like a real one does.
 */
class HireReview extends SimActivity
{
    public function __construct(private readonly HireReviewService $reviews) {}

    public function key(): string
    {
        return 'biz.review';
    }

    public function title(): string
    {
        return 'rate the job';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_ERRAND;
    }

    public function module(): ?string
    {
        return 'hire_me';
    }

    public function minutes(): int
    {
        return 10;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::SOCIAL => 16, Needs::GROWTH => 8, Needs::LEISURE => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['punctual' => .8, 'social' => .5];
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already left their feedback today.';
        }

        return $citizen->user === null || $this->owing($citizen) === null ? 'Nothing finished to rate.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $invoice = $this->owing($citizen);

        if ($invoice === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The paperwork was not ready.');
        }

        $tags = (array) config('atutu.hire_me.review_tags.service', ['punctual']);
        $rating = $ctx->rng->between('rating', 2, 5);

        $this->reviews->create($citizen->user, $invoice, [
            'rating' => $rating,
            'comment' => $rating >= 4
                ? 'Turned up when they said they would and the job held up.'
                : 'Got it done, but I would ask for a clearer quote first.',
            'tags' => array_slice((array) $tags, $ctx->rng->between('tag', 0, max(0, count($tags) - 1)), 2),
        ]);

        $request = $invoice->serviceRequest;

        return ActivityOutcome::acted(
            title: 'rated a finished job',
            entityType: HireInvoice::class,
            entityId: $invoice->id,
            counterpartyUserId: (int) $invoice->professional_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => (string) ($request?->title ?? $invoice->number),
                'rating' => $rating,
            ],
        );
    }

    private function owing(SimCitizen $citizen): ?HireInvoice
    {
        if ($citizen->user === null) {
            return null;
        }

        return $this->reviews->pendingFor($citizen->user)->first();
    }
}
