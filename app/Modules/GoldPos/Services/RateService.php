<?php

namespace App\Modules\GoldPos\Services;

use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The rate card: what a kyattha of gold is worth, by purity, by date, by counter.
 *
 * A price is quoted per ကျပ်သား at a purity the card itself names, so the shop
 * never converts in its head: a 965 chain priced against a 999 card is worth its
 * own fine gold at that card, and the maths that says so is in one place.
 *
 * A branch line wins over a workspace line because a shop that pays more at the
 * Mandalay counter than at the Yangtze one is doing it on purpose. A fineness with
 * no line of its own falls back on the purest one the card carries — which is what
 * a bench does when the morning price is out and the afternoon test has not been.
 */
class RateService
{
    /**
     * The purities a card starts with, richest first: 24, 22⅓, 22, 21⅙, 21⅖, 18
     * and 14 carat — the stamps a Myanmar shop actually sees across the counter.
     */
    public const DEFAULT_LADDER = [1000, 999, 965, 917, 900, 750, 585];

    public const MAX_PRICE = 10_000_000_000;

    public function __construct(
        private readonly SuiteContext $context,
        private readonly BranchService $branches,
    ) {}

    /**
     * @return list<int>
     */
    public function ladder(SuiteWorkspace $workspace): array
    {
        $stored = $this->settings($workspace)['ladder'] ?? self::DEFAULT_LADDER;
        $ladder = [];

        foreach ((array) $stored as $fineness) {
            $fineness = GoldUnits::fineness((int) $fineness);

            if (! in_array($fineness, $ladder, true)) {
                $ladder[] = $fineness;
            }
        }

        rsort($ladder);

        return $ladder === [] ? self::DEFAULT_LADDER : $ladder;
    }

    /**
     * The card as the counter reads it: one row per purity, showing the price the
     * shop would pay and the price it would ask, and where each came from.
     *
     * @return array{effective_on: string, kind: string, rows: list<array<string, mixed>>}
     */
    public function card(SuiteWorkspace $workspace, string $kind, mixed $branchId = null, mixed $on = null): array
    {
        $this->assertKind($kind);
        $date = $this->date($on);
        $branch = $this->branches->find($workspace, $branchId);
        $rows = [];

        foreach ($this->purities($workspace, $kind, $branch, $date) as $fineness) {
            $buy = $this->latest($workspace, Rate::KIND_BUY, $branch, $fineness, $date);
            $sell = $this->latest($workspace, Rate::KIND_SELL, $branch, $fineness, $date);
            $line = $kind === Rate::KIND_SELL ? $sell : $buy;

            $rows[] = [
                'fineness' => $fineness,
                'carat' => GoldUnits::carat($fineness),
                'buy' => $buy === null ? null : $this->row($buy),
                'sell' => $sell === null ? null : $this->row($sell),
                'spread' => $buy !== null && $sell !== null
                    ? max(0, (int) $sell->price_per_kyattha - (int) $buy->price_per_kyattha)
                    : null,
                'from' => $line?->branch_id !== null ? 'branch' : ($line !== null ? 'workspace' : null),
                'effective_on' => $line?->effective_on?->toDateString(),
            ];
        }

        return ['effective_on' => $date->toDateString(), 'kind' => $kind, 'rows' => $rows];
    }

    /**
     * What one price is for a piece of gold at a given purity on a given day.
     *
     * @return array{price_per_kyattha: int, rate_fineness: int, making_charge_per_kyattha: int, wastage_bps: int, effective_on: string, source: string}
     */
    public function priceFor(
        SuiteWorkspace $workspace,
        string $kind,
        mixed $branchId,
        int $fineness,
        mixed $on = null,
    ): array {
        $this->assertKind($kind);
        $branch = $this->branches->find($workspace, $branchId);
        $rate = $this->latest($workspace, $kind, $branch, GoldUnits::fineness($fineness), $this->date($on))
            ?? $this->fallback($workspace, $kind, $branch, $this->date($on));

        if ($rate === null) {
            throw ValidationException::withMessages([
                'rate' => ['There is no '.$kind.' price on the card yet — set one before weighing gold against it.'],
            ]);
        }

        return [
            'price_per_kyattha' => (int) $rate->price_per_kyattha,
            'rate_fineness' => (int) $rate->fineness,
            'making_charge_per_kyattha' => (int) $rate->making_charge_per_kyattha,
            'wastage_bps' => (int) $rate->wastage_bps,
            'effective_on' => $rate->effective_on->toDateString(),
            'source' => $rate->branch_id !== null ? 'branch' : 'workspace',
        ];
    }

    /**
     * The lines a shop is standing on today, newest first, whatever the card looks
     * like: the counter reads a movement in a price as the date it was written.
     *
     * @return Collection<int, Rate>
     */
    public function history(SuiteWorkspace $workspace, string $kind, mixed $branchId = null, ?int $days = null): Collection
    {
        $this->assertKind($kind);
        $days ??= max(1, (int) config('atutu.suite.gold.rate_history_days', 90));

        return Rate::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', $kind)
            ->when($branchId !== null && $branchId !== '', fn ($q) => $q->where('branch_id', (int) $branchId))
            ->when($branchId === null || $branchId === '', fn ($q) => $q->whereNull('branch_id'))
            ->whereDate('effective_on', '>=', now()->subDays($days)->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->limit(500)
            ->get();
    }

    /**
     * Write a day's card.
     *
     * One line per purity, replacing what the shop already said for that date: a
     * price list is not a log, and a morning corrected in the afternoon is one
     * price, not two.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function publish(
        SuiteWorkspace $workspace,
        string $kind,
        mixed $on,
        array $lines,
        mixed $branchId = null,
        ?SuiteMember $actor = null,
    ): Collection {
        $this->assertKind($kind);
        $date = $this->date($on);

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => ['Write at least one price.']]);
        }

        $ceiling = max(1, (int) config('atutu.suite.gold.lines_max', 60));

        if (count($lines) > $ceiling) {
            throw ValidationException::withMessages(['lines' => ['One card prices up to '.$ceiling.' purities at a time.']]);
        }

        $branch = $branchId === null || $branchId === '' ? null : $this->branches->resolve($workspace, $branchId);
        $saved = collect();

        foreach ($lines as $index => $line) {
            $fineness = GoldUnits::fineness((int) ($line['fineness'] ?? 0));
            $price = $this->money($line['price_per_kyattha'] ?? 0, "lines.{$index}.price_per_kyattha", $kind);
            $making = $this->money($line['making_charge_per_kyattha'] ?? 0, "lines.{$index}.making_charge_per_kyattha", $kind.' making');
            $wastageBps = max(0, min(10_000, (int) ($line['wastage_bps'] ?? 0)));

            $row = Rate::query()
                ->where('workspace_id', $workspace->id)
                ->where('kind', $kind)
                ->where('fineness', $fineness)
                ->whereDate('effective_on', $date->toDateString())
                ->when($branch === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branch->id))
                ->first();

            $fields = [
                'price_per_kyattha' => $price,
                'making_charge_per_kyattha' => $making,
                'wastage_bps' => $wastageBps,
                'note' => $this->text($line['note'] ?? null, 200),
            ];

            if ($row === null) {
                $row = Rate::query()->create(array_merge($fields, [
                    'workspace_id' => $workspace->id,
                    'branch_id' => $branch?->id,
                    'kind' => $kind,
                    'fineness' => $fineness,
                    'effective_on' => $date->toDateString(),
                    'created_by' => $actor?->id,
                ]));
            } else {
                $row->fill($fields)->save();
                $row = $row->fresh();
            }

            $saved->push($row);
        }

        return $saved;
    }

    public function latest(
        SuiteWorkspace $workspace,
        string $kind,
        ?Branch $branch,
        int $fineness,
        Carbon $date,
    ): ?Rate {
        if ($branch !== null) {
            $line = $this->query($workspace, $kind, $date)->where('branch_id', $branch->id)
                ->where('fineness', $fineness)->first();

            if ($line !== null) {
                return $line;
            }
        }

        return $this->query($workspace, $kind, $date)->whereNull('branch_id')
            ->where('fineness', $fineness)->first();
    }

    /**
     * The purities a card shows: the shop's ladder, plus anything it has priced
     * outside the ladder, so a one-off 916 test does not vanish from the screen.
     *
     * @return list<int>
     */
    private function purities(SuiteWorkspace $workspace, string $kind, ?Branch $branch, Carbon $date): array
    {
        $purities = $this->ladder($workspace);

        $extra = Rate::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', $kind)
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch->id), fn ($q) => $q->whereNull('branch_id'))
            ->whereDate('effective_on', '<=', $date->toDateString())
            ->distinct()
            ->pluck('fineness')
            ->map(static fn (int $f): int => GoldUnits::fineness($f))
            ->all();

        $all = array_values(array_unique(array_merge($purities, $extra)));
        rsort($all);

        return $all;
    }

    private function fallback(SuiteWorkspace $workspace, string $kind, ?Branch $branch, Carbon $date): ?Rate
    {
        foreach ($this->ladder($workspace) as $fineness) {
            $rate = $this->latest($workspace, $kind, $branch, $fineness, $date);

            if ($rate !== null) {
                return $rate;
            }
        }

        return $this->query($workspace, $kind, $date)->orderByDesc('fineness')->first();
    }

    private function query(SuiteWorkspace $workspace, string $kind, Carbon $date): \Illuminate\Database\Eloquent\Builder
    {
        return Rate::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', $kind)
            ->whereDate('effective_on', '<=', $date->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Rate $rate): array
    {
        return [
            'id' => (int) $rate->id,
            'price_per_kyattha' => (int) $rate->price_per_kyattha,
            'making_charge_per_kyattha' => (int) $rate->making_charge_per_kyattha,
            'wastage_bps' => (int) $rate->wastage_bps,
            'effective_on' => $rate->effective_on->toDateString(),
            'note' => $rate->note,
        ];
    }

    private function money(mixed $value, string $key, string $what): int
    {
        $value = is_numeric($value) ? (int) $value : -1;

        if ($value < 0 || $value > self::MAX_PRICE) {
            throw ValidationException::withMessages([$key => ['A '.$what.' price is a whole number of kyat up to '.number_format(self::MAX_PRICE).'.']]);
        }

        return $value;
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, Rate::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A card is either the price the shop pays or the price it asks.']]);
        }
    }

    private function settings(SuiteWorkspace $workspace): array
    {
        return $this->context->settings(SuiteApps::GOLD_POS, [
            'ladder' => self::DEFAULT_LADDER,
            'units' => [],
        ]);
    }

    private function date(mixed $on): Carbon
    {
        if ($on === null || $on === '') {
            return Carbon::today();
        }

        try {
            return Carbon::parse((string) (is_object($on) ? $on->toDateString() : $on))->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['effective_on' => ['That is not a date.']]);
        }
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
