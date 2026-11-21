<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\ForecastTarget;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What this month is worth, and what it was supposed to be worth.
 *
 * A deal is counted where its own expected close date puts it, and it is counted
 * three ways at once: what is already in the till this month, what the stages say
 * is nearly certain, and what is still a hope. That is the whole reason a manager
 * reads a forecast rather than a total — a pipeline of ten deals at ten percent
 * and a pipeline of one deal at ninety are the same money on a list and nothing
 * like it on a forecast.
 *
 * A deal with no close date is not thrown away; it is named `unscheduled`, because
 * the most common reason a forecast misses is a seller who means to set the date
 * later, and a number that hides that says the month is safe when it is only
 * undecided.
 */
class ForecastService
{
    /**
     * The odds a stage has to reach before its deal counts as good for the month.
     */
    public const COMMITTED_AT = 75;

    public const BEST_CASE_AT = 40;

    /**
     * @return Collection<int, ForecastTarget>
     */
    public function targets(SuiteWorkspace $workspace, ?Carbon $period = null): Collection
    {
        return ForecastTarget::query()
            ->with('member')
            ->where('workspace_id', $workspace->id)
            ->when($period !== null, fn ($query) => $query->whereDate('period', $period->copy()->startOfMonth()->toDateString()))
            ->orderByDesc('period')
            ->orderBy('member_id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function saveTarget(SuiteWorkspace $workspace, array $attributes): ForecastTarget
    {
        $period = $this->period($attributes['period'] ?? null);
        $member = $this->member($workspace, $attributes['member_id'] ?? null);
        $amount = (int) round((float) ($attributes['amount'] ?? 0));

        if ($amount < 0 || $amount > 1000000000000) {
            throw ValidationException::withMessages(['amount' => ['A target is a number of money, not a wish.']]);
        }

        // One row per (workspace, seat, month): a second target for the same month
        // would leave the forecast guessing which of two numbers the shop means.
        $target = ForecastTarget::query()
            ->where('workspace_id', $workspace->id)
            ->when($member === null,
                fn ($query) => $query->whereNull('member_id'),
                fn ($query) => $query->where('member_id', $member->id))
            ->whereDate('period', $period->toDateString())
            ->first();

        $fields = [
            'member_id' => $member?->id,
            'period' => $period->toDateString(),
            'amount' => $amount,
            'currency' => $workspace->currencyCode(),
            'note' => $this->text($attributes['note'] ?? null, 300),
        ];

        if ($target === null) {
            return ForecastTarget::query()->create($fields + ['workspace_id' => $workspace->id]);
        }

        $target->fill($fields)->save();

        return $target->fresh();
    }

    public function removeTarget(ForecastTarget $target): void
    {
        $target->delete();
    }

    /**
     * @return array<string, mixed>
     */
    public function forecast(
        SuiteWorkspace $workspace,
        ?Carbon $period = null,
        ?Pipeline $pipeline = null,
        bool $withOwners = false,
    ): array {
        $period = ($period ?? Carbon::today())->copy()->startOfMonth();
        $from = $period->copy();
        $to = $period->copy()->endOfMonth();
        $currency = $workspace->currencyCode();

        $open = Deal::query()
            ->with('stage')
            ->where('workspace_id', $workspace->id)
            ->where('status', Deal::STATUS_OPEN)
            ->when($pipeline !== null, fn ($query) => $query->where('pipeline_id', $pipeline->id))
            ->get();

        $buckets = [
            'committed' => 0,
            'best_case' => 0,
            'pending' => 0,
            'unscheduled' => 0,
            'outside' => 0,
            'weighted' => 0,
            'open_in_period' => 0,
        ];
        $counts = ['committed' => 0, 'best_case' => 0, 'pending' => 0, 'unscheduled' => 0];

        /** @var Collection<int, Deal> $inPeriod */
        $inPeriod = $open->filter(static fn (Deal $deal): bool => $deal->expected_close_on !== null
            && $deal->expected_close_on->betweenIncluded($from, $to));

        foreach ($open as $deal) {
            $amount = (int) $deal->amount;
            $probability = (int) $deal->probability;

            if ($deal->expected_close_on === null) {
                $buckets['unscheduled'] += $amount;
                $counts['unscheduled']++;
            } elseif (! $deal->expected_close_on->betweenIncluded($from, $to)) {
                $buckets['outside'] += $amount;
            } else {
                $buckets['open_in_period'] += $amount;

                $key = match (true) {
                    $probability >= self::COMMITTED_AT => 'committed',
                    $probability >= self::BEST_CASE_AT => 'best_case',
                    default => 'pending',
                };

                $buckets[$key] += $amount;
                $counts[$key]++;
            }

            $buckets['weighted'] += $deal->weightedAmount();
        }

        $closed = Deal::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', Deal::STATUS_OPEN)
            ->when($pipeline !== null, fn ($query) => $query->where('pipeline_id', $pipeline->id))
            ->whereBetween('closed_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get(['status', 'amount']);

        $won = (int) $closed->where('status', Deal::STATUS_WON)->sum('amount');
        $lost = (int) $closed->where('status', Deal::STATUS_LOST)->sum('amount');

        $target = ForecastTarget::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('member_id')
            ->whereDate('period', $period->toDateString())
            ->value('amount');

        $expected = $won + $buckets['committed'] + intdiv($buckets['best_case'], 2);
        $optimistic = $won + $buckets['committed'] + $buckets['best_case'] + $buckets['pending'];

        return array_filter([
            'period' => $period->toDateString(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'currency' => $currency,
            'pipeline_id' => $pipeline?->id,
            'target' => $target === null ? null : (int) $target,
            'won' => $won,
            'lost' => $lost,
            'expected' => $expected,
            'optimistic' => $optimistic,
            'weighted' => $buckets['weighted'],
            'gap' => $target === null ? null : max(0, (int) $target - $expected),
            'attainment' => $target === null || (int) $target <= 0
                ? null
                : (int) round($expected * 100 / (int) $target),
            'deals' => $counts + ['in_period' => $inPeriod->count(), 'open' => $open->count()],
            'buckets' => $buckets,
            'owners' => $withOwners ? $this->owners($workspace, $period, $from, $to, $open) : null,
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * The same month, seen seat by seat, with each seat's own target beside it.
     *
     * @param  Collection<int, Deal>  $open
     * @return list<array<string, mixed>>
     */
    private function owners(SuiteWorkspace $workspace, Carbon $period, Carbon $from, Carbon $to, Collection $open): array
    {
        $targets = ForecastTarget::query()
            ->where('workspace_id', $workspace->id)
            ->whereDate('period', $period->toDateString())
            ->whereNotNull('member_id')
            ->get()
            ->keyBy('member_id');

        $seats = SuiteMember::query()
            ->with('user')
            ->where('workspace_id', $workspace->id)
            ->where('status', SuiteMember::STATUS_ACTIVE)
            ->orderBy('role')
            ->orderBy('id')
            ->get();

        $won = Deal::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', Deal::STATUS_WON)
            ->whereBetween('closed_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get(['owner_member_id', 'amount'])
            ->groupBy('owner_member_id')
            ->map(static fn (Collection $rows): int => (int) $rows->sum('amount'));

        return $seats->map(static function (SuiteMember $seat) use ($open, $targets, $won, $from, $to): array {
            $held = $open->where('owner_member_id', $seat->id);

            // The same window the headline uses: a seat's month counts the deals
            // expected in it, not every deal the seat happens to be holding.
            $inPeriod = $held->filter(static fn (Deal $deal): bool => $deal->expected_close_on !== null
                && $deal->expected_close_on->betweenIncluded($from, $to));

            $committed = (int) $inPeriod->filter(static fn (Deal $deal): bool => (int) $deal->probability >= self::COMMITTED_AT)->sum('amount');
            $bestCase = (int) $inPeriod->filter(static fn (Deal $deal): bool => (int) $deal->probability >= self::BEST_CASE_AT
                && (int) $deal->probability < self::COMMITTED_AT)->sum('amount');

            $target = (int) ($targets->get($seat->id)?->amount ?? 0);
            $closed = (int) ($won->get($seat->id) ?? 0);
            $expected = $closed + $committed + intdiv($bestCase, 2);

            return [
                'member_id' => (int) $seat->id,
                'name' => (string) ($seat->user?->name ?? 'Seat '.$seat->id),
                'role' => (string) $seat->role,
                'open_deals' => $held->count(),
                'open_amount' => (int) $held->sum('amount'),
                'in_period' => $inPeriod->count(),
                'unscheduled' => $held->whereNull('expected_close_on')->count(),
                'committed' => $committed,
                'best_case' => $bestCase,
                'weighted' => (int) $held->sum(static fn (Deal $deal): int => $deal->weightedAmount()),
                'won' => $closed,
                'target' => $target > 0 ? $target : null,
                'expected' => $expected,
                'gap' => $target > 0 ? max(0, $target - $expected) : null,
                'attainment' => $target > 0 ? (int) round($expected * 100 / $target) : null,
            ];
        })->values()->all();
    }

    private function period(mixed $value): Carbon
    {
        $value = trim((string) $value);

        if ($value === '') {
            throw ValidationException::withMessages(['period' => ['Say which month the target is for.']]);
        }

        try {
            return Carbon::parse($value)->startOfMonth();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['period' => ['A target is filed against a month.']]);
        }
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?SuiteMember
    {
        if ($id === null || $id === '' || (int) $id === 0) {
            return null;
        }

        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->find((int) $id);

        if ($member === null) {
            throw ValidationException::withMessages(['member_id' => ['That seat is not in this workspace.']]);
        }

        return $member;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
