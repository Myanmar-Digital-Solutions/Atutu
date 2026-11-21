<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Collection;

/**
 * Picking one of the quotes and putting the fare in escrow.
 *
 * The customer's money leaves their wallet here, into the module's own escrow, and
 * only reaches the professional when the job is marked done — so a simulated town
 * exercises the same hold-and-release path a real one does, and nothing is minted.
 */
class HireAccept extends SimActivity
{
    public function __construct(private readonly HireMeService $hire) {}

    public function key(): string
    {
        return 'biz.accept';
    }

    public function title(): string
    {
        return 'choose a quote';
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
        return 20;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::SHELTER => 20, Needs::LEISURE => 10];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .8, 'punctual' => .6];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(1000, intdiv((int) $citizen->personaValue('salary', 240000), 10));
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already hired someone today.';
        }

        return $this->choice($citizen, $ctx) === null ? 'No offers to choose from yet.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $found = $this->choice($citizen, $ctx);

        if ($found === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The offers came in too high.');
        }

        [$request, $bid] = $found;

        if (! $ctx->money->canAfford($citizen, $ctx->now, (int) $bid->amount)) {
            return ActivityOutcome::skipped(
                $this->title(),
                'Cannot cover a '.Money::format((int) $bid->amount, $request->currency).' quote.',
                ['subject' => $request->title],
            );
        }

        $accepted = $this->hire->acceptBid($citizen->user, $request, $bid);

        $citizen->putAsset('hired_request_id', $accepted->id);

        return ActivityOutcome::acted(
            title: 'hired '.($accepted->professional?->displayName() ?? 'someone'),
            amount: -(int) $bid->amount,
            entityType: HireServiceRequest::class,
            entityId: $accepted->id,
            counterpartyUserId: (int) $bid->professional_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $accepted->title,
                'bid_id' => $bid->id,
                'profession' => $accepted->profession,
            ],
        );
    }

    /**
     * The cheapest plausible offer on one of their open requests, chosen from the
     * three lowest quotes so a town of customers does not crowd onto one provider.
     *
     * @return array{0: HireServiceRequest, 1: HireBid}|null
     */
    private function choice(SimCitizen $citizen, SimContext $ctx): ?array
    {
        if ($citizen->user === null) {
            return null;
        }

        $requests = HireServiceRequest::query()
            ->with(['bids' => fn ($query) => $query->where('status', HireBid::STATUS_PENDING)])
            ->where('customer_id', $citizen->user_id)
            ->where('status', HireServiceRequest::STATUS_OPEN)
            ->where(fn ($query) => $query->whereNull('bidding_closes_at')->orWhere('bidding_closes_at', '>', now()))
            ->orderBy('id')
            ->limit(4)
            ->get()
            ->filter(fn (HireServiceRequest $request): bool => $this->offers($request)->isNotEmpty())
            ->values();

        $request = $ctx->rng->pick('request', $requests->all());

        if ($request === null) {
            return null;
        }

        $offers = $this->offers($request)
            ->sortBy(fn (HireBid $bid): int => (int) $bid->amount)
            ->values()
            ->take(3)
            ->all();

        $bid = $ctx->rng->pick('bid:'.$request->id, $offers);

        return $bid === null ? null : [$request, $bid];
    }

    private function offers(HireServiceRequest $request): Collection
    {
        return $request->bids->filter(
            fn (HireBid $bid): bool => (int) $bid->professional_id !== (int) $request->customer_id
                && ($bid->expires_at === null || $bid->expires_at->isFuture()),
        );
    }
}
