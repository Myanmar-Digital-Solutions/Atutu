<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Wallet\Support\Money;

/**
 * Sending a quote out.
 *
 * This is the freelance half of the town's income: a citizen with an approved
 * HireMe! profile answers a neighbour's request at a price inside their budget. The
 * quote itself earns nothing — `work.gig` is where the money lands — but a person
 * who never quotes never gets hired, so the scorer treats it as income-seeking.
 */
class WorkBid extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly HireMeService $hire) {}

    public function key(): string
    {
        return 'work.bid';
    }

    public function title(): string
    {
        return 'send a quote';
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
        return 25;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 18, Needs::GROWTH => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .9, 'social' => .4];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(8000, intdiv((int) $citizen->personaValue('salary', 240000), 8));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 3) {
            return 'Sent enough quotes for one day.';
        }

        if ($this->profile($citizen) === null) {
            return 'Is not registered to work on HireMe!.';
        }

        return $this->target($citizen, $ctx) === null ? 'No open request matching their trade.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $profile = $this->profile($citizen);
        $request = $this->target($citizen, $ctx);

        if ($profile === null || $request === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Someone else got in first.');
        }

        $amount = $this->quote($request, $ctx);

        $bid = $this->hire->placeBid($citizen->user, $request, [
            'amount' => $amount,
            'eta_minutes' => $ctx->rng->between('eta', 15, 90),
            'message' => 'I can do this. '.Money::format($amount, $request->currency).', starting within the hour.',
        ]);

        $citizen->putAsset('open_bid_request_id', $request->id);

        return ActivityOutcome::acted(
            title: 'quoted on a job',
            entityType: HireBid::class,
            entityId: $bid->id,
            counterpartyUserId: (int) $request->customer_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -3],
            metadata: [
                'subject' => $request->title,
                'quoted' => $amount,
                'request_id' => $request->id,
            ],
        );
    }

    private function profile(SimCitizen $citizen): ?HireProfile
    {
        return HireProfile::query()
            ->where('user_id', $citizen->user_id)
            ->where('status', HireProfile::STATUS_APPROVED)
            ->first();
    }

    /**
     * Open requests from other citizens in this trade that they have not quoted on
     * yet, while the bidding window is still running.
     */
    private function target(SimCitizen $citizen, SimContext $ctx): ?HireServiceRequest
    {
        $profile = $this->profile($citizen);
        $neighbours = $this->neighbours($ctx);

        if ($profile === null || $neighbours === []) {
            return null;
        }

        $ids = HireServiceRequest::query()
            ->where('status', HireServiceRequest::STATUS_OPEN)
            ->where('profession', $profile->profession)
            ->whereIn('customer_id', $neighbours)
            ->where('customer_id', '!=', $citizen->user_id)
            ->where(fn ($query) => $query->whereNull('bidding_closes_at')->orWhere('bidding_closes_at', '>', now()))
            ->whereDoesntHave('bids', fn ($query) => $query->where('hire_profile_id', $profile->id))
            ->orderByDesc('id')
            ->limit(8)
            ->pluck('id')
            ->all();

        $id = $ctx->rng->pick('request:'.$profile->id, $ids);

        return $id === null ? null : HireServiceRequest::query()->find($id);
    }

    /**
     * A quote inside the customer's own band: at their stated minimum, nudged toward
     * the maximum when the job is urgent, and always within the module's limits.
     */
    private function quote(HireServiceRequest $request, SimContext $ctx): int
    {
        $min = max((int) $request->budget_min, $this->hire->minBudget());
        $max = max($min, min((int) ($request->budget_max ?: $min * 1.3), $this->hire->maxBudget()));

        return $ctx->rng->between('quote:'.$request->id, $min, $max);
    }
}
