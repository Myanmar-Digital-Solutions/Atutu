<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * Asking somebody else to fix the thing you cannot.
 *
 * A citizen only ever wants a trade that exists in the town, so a request is a real
 * invitation to a real neighbour rather than a post into the void. Publishing is
 * free here (the module's posting fee defaults to zero) and the money moves later,
 * when the customer accepts a quote.
 */
class HireRequest extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly HireMeService $hire) {}

    public function key(): string
    {
        return 'biz.request';
    }

    public function title(): string
    {
        return 'ask for help';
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
        return 30;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[8, 20]];
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::SHELTER => 22, Needs::LEISURE => 12];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .5, 'punctual' => .5];
    }

    public function estimateCost(SimCitizen $citizen, SimContext $ctx): int
    {
        return max(0, $this->hire->postingFee());
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'Already asked for help today.';
        }

        if ($this->openRequests($citizen) >= 1) {
            return 'Still waiting on the last request.';
        }

        return $this->trade($citizen, $ctx) === null ? 'Nobody in town offers that service.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $trade = $this->trade($citizen, $ctx);

        if ($trade === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Nobody was left to ask.');
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $budget = max($this->hire->minBudget(), $ctx->rng->between('budget', 12000, 120000));
        $ceiling = min($this->hire->maxBudget(), (int) round($budget * 1.4));

        $request = $this->hire->createRequest($citizen->user, [
            'profession' => $trade,
            'title' => $this->headline($trade, $ctx),
            'description' => 'Need a '.$trade.' around '.$area.'. Reasonable rates, cash on completion not possible so use the in-app payment.',
            'budget_type' => HireServiceRequest::BUDGET_FIXED,
            'budget_min' => $budget,
            'budget_max' => $ceiling,
            'urgency' => $ctx->rng->pick('urgency', [
                HireServiceRequest::URGENCY_FLEXIBLE,
                HireServiceRequest::URGENCY_TODAY,
            ]),
            'address' => $area.', Yangon',
            'latitude' => (float) $citizen->personaValue('home_lat', 16.7860),
            'longitude' => (float) $citizen->personaValue('home_lng', 96.1560),
        ]);

        return ActivityOutcome::acted(
            title: 'asked for a '.$trade,
            amount: -(int) $request->posting_fee,
            entityType: HireServiceRequest::class,
            entityId: $request->id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $request->title,
                'profession' => $trade,
                'budget_min' => (int) $request->budget_min,
            ],
        );
    }

    private function headline(string $trade, SimContext $ctx): string
    {
        $need = $ctx->rng->pick('need', [
            'Water leak under the kitchen sink',
            'Fan makes a noise and will not spin',
            'Socket sparks when anything is plugged in',
            'Bathroom drain is running slow',
            'Wiring for a new aircon unit',
            'Motorcycle will not start in the morning',
            'House needs a deep clean before the visitors',
            'Photos for the shop relaunch',
        ]);

        return $need.' — need a '.$trade;
    }

    private function openRequests(SimCitizen $citizen): int
    {
        return $citizen->user === null
            ? 0
            : HireServiceRequest::query()
                ->where('customer_id', $citizen->user_id)
                ->whereIn('status', [
                    HireServiceRequest::STATUS_OPEN,
                    HireServiceRequest::STATUS_ASSIGNED,
                    HireServiceRequest::STATUS_IN_PROGRESS,
                ])
                ->count();
    }

    /**
     * A trade another citizen actually offers, and not the one they already do for
     * a living — a plumber does not advertise plumbing work to themselves.
     */
    private function trade(SimCitizen $citizen, SimContext $ctx): ?string
    {
        $own = (string) $citizen->personaValue('hire_profession', '');
        $trades = array_values(array_filter(
            $this->availableTrades($ctx),
            static fn (string $trade): bool => $trade !== $own,
        ));

        return $ctx->rng->pick('trade', $trades);
    }

    /**
     * @return list<string>
     */
    private function availableTrades(SimContext $ctx): array
    {
        $neighbours = $this->neighbours($ctx);

        if ($neighbours === []) {
            return [];
        }

        return $ctx->memo('hire-trades', static fn (): array => HireProfile::query()
            ->approved()
            ->whereIn('user_id', $neighbours)
            ->distinct()
            ->pluck('profession')
            ->map(static fn ($profession): string => (string) $profession)
            ->values()
            ->all());
    }
}
