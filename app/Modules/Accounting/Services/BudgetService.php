<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Budget;
use App\Modules\Accounting\Models\BudgetLine;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What a workspace planned, kept beside what the ledger says happened.
 *
 * A budget never posts. It is a number about an account and a stretch of time, and
 * the only place it meets the money is at read time, when the ledger is asked for
 * the movement those accounts carried. That is what makes it safe to change a
 * plan on a Tuesday: the journals behind it were written by documents, and a
 * budget cannot rewrite one of them.
 *
 * The comparison is done in whole months, because a plan is written monthly. A
 * window that starts on the 12th still counts January in full — the alternative
 * is a report that tells a merchant they are under budget for a reason that is
 * only the calendar.
 */
class BudgetService
{
    public function __construct(private readonly ReportsService $reports) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Budget $budget = null): Budget
    {
        $account = Account::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) ($attributes['account_id'] ?? 0))
            ->first();

        if ($account === null) {
            throw ValidationException::withMessages(['account_id' => 'No such account in this workspace.']);
        }

        if ((bool) $account->is_archived) {
            throw ValidationException::withMessages(['account_id' => "{$account->name} is archived, so a plan would be kept against an account nobody uses."]);
        }

        // A year is the shortest honest unit of a plan: 2026 means January to
        // December, and the months inside it can still be written differently.
        $from = $this->month($attributes['period_start'] ?? '', 'period_start', 'Say which year or month the plan covers.');
        $ends = trim((string) ($attributes['period_end'] ?? ''));
        $to = $ends === ''
            ? $from->copy()->endOfYear()
            : $this->month($ends, 'period_end', 'Say where the plan ends.');
        $to = $to->copy()->endOfMonth();

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['period_end' => 'The plan ends before it starts.']);
        }

        $duplicate = Budget::query()
            ->where('workspace_id', $workspace->id)
            ->where('account_id', $account->id)
            ->whereDate('period_start', $from->toDateString())
            ->whereDate('period_end', $to->toDateString())
            ->when($budget !== null, fn ($q) => $q->whereKeyNot($budget->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'account_id' => "{$account->name} already has a plan for those months. Change that one instead of adding a second.",
            ]);
        }

        $months = $this->months($from, $to);
        $lines = $this->lines($attributes['lines'] ?? [], $months, $from, $to);
        $amount = $lines === []
            ? max(0, (int) ($attributes['amount'] ?? 0))
            : array_sum(array_column($lines, 'amount'));

        $budget ??= new Budget(['workspace_id' => $workspace->id]);
        $budget->workspace_id = $workspace->id;
        $budget->account_id = (int) $account->id;
        $budget->period_start = $from;
        $budget->period_end = $to;
        $budget->amount = $amount;
        $budget->notes = trim((string) ($attributes['notes'] ?? '')) ?: null;
        $budget->created_by ??= $attributes['created_by'] ?? null;
        $budget->save();

        $budget->lines()->delete();

        foreach ($lines as $line) {
            BudgetLine::query()->create([
                'budget_id' => $budget->id,
                'month' => $line['month'],
                'amount' => $line['amount'],
            ]);
        }

        return $budget->fresh('lines');
    }

    /**
     * A plan is not evidence, so it is removed rather than archived: the ledger
     * never referred to it, and nothing is left dangling when it goes.
     */
    public function remove(SuiteWorkspace $workspace, Budget $budget): void
    {
        $budget->lines()->delete();
        $budget->delete();
    }

    /**
     * @return Collection<int, Budget>
     */
    public function listFor(SuiteWorkspace $workspace, ?Carbon $from = null, ?Carbon $to = null): Collection
    {
        return Budget::query()
            ->where('workspace_id', $workspace->id)
            ->with(['account', 'lines'])
            ->when($from !== null && $to !== null, fn ($q) => $q->between($from, $to))
            ->orderBy('period_start')
            ->orderBy('account_id')
            ->get();
    }

    /**
     * Budget beside actual, account by account.
     *
     * With a window, every plan is measured over the months of that window it
     * covers. Without one, each plan is measured over its own months that have
     * already happened — a plan for the year is judged against the year so far,
     * not against a year that has not been lived yet.
     *
     * @return array<string, mixed>
     */
    public function variance(SuiteWorkspace $workspace, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $own = $from === null || $to === null;
        $budgets = $this->listFor($workspace, $own ? null : $from, $own ? null : $to);

        if ($budgets->isEmpty()) {
            return [
                'from' => $own ? null : $from->toDateString(),
                'to' => $own ? null : $to->copy()->endOfMonth()->toDateString(),
                'months' => [],
                'rows' => [],
                'budget' => 0,
                'actual' => 0,
                'variance' => 0,
            ];
        }

        $today = Carbon::today();
        $windowMonths = $own ? [] : $this->months($from, $to->copy()->endOfMonth());

        // The ledger is read once, over the widest stretch any of the plans
        // touches: one read of the months, however many plans are compared.
        $readFrom = $own
            ? $budgets->sortBy('period_start')->first()->period_start->copy()->startOfMonth()
            : $from->copy()->startOfMonth();
        $readTo = $own
            ? $budgets->sortByDesc('period_end')->first()->period_end->copy()->endOfMonth()
            : $to->copy()->endOfMonth();

        $byMonth = $this->reports->monthlySums($workspace, $readFrom->copy()->startOfDay(), $readTo->copy()->startOfDay());

        $rows = [];
        $planned = 0;
        $happened = 0;
        $months = [];

        foreach ($budgets as $budget) {
            $account = $budget->account;

            if ($account === null) {
                continue;
            }

            // A window measures every plan over the same months, whether or not
            // the plan covers them: spending in a month nobody planned is still
            // spending, and it belongs in the same row as the plan.
            $measured = $own ? $this->elapsedMonths($budget, $today) : $windowMonths;

            $monthly = [];
            $budgeted = 0;
            $actual = 0;

            foreach ($measured as $month) {
                $key = $month->toDateString();
                $covers = $month->gte($budget->period_start->copy()->startOfMonth())
                    && $month->lte($budget->period_end->copy()->startOfMonth());
                $plan = $covers ? (int) $budget->monthAmount($month) : 0;
                $line = $this->signed($account, $byMonth[$key] ?? [], (int) $account->id);

                $monthly[] = ['month' => $key, 'budget' => $plan, 'actual' => $line];

                $budgeted += $plan;
                $actual += $line;
                $months[$key] = true;
            }

            $over = $account->type === Account::TYPE_INCOME ? $actual < $budgeted : $actual > $budgeted;

            $planned += $budgeted;
            $happened += $actual;

            $rows[] = [
                'budget_id' => (int) $budget->id,
                'account_id' => (int) $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'period_start' => $budget->period_start->toDateString(),
                'period_end' => $budget->period_end->toDateString(),
                // The whole plan, and the part of it the months that have gone
                // asked for: a year says 120,000 and November has asked for 110,000
                // of it, so both numbers are worth saying.
                'plan' => (int) $budget->amount,
                'budget' => $budgeted,
                'actual' => $actual,
                'variance' => $actual - $budgeted,
                'used_percent' => $budgeted > 0 ? (int) round(($actual / $budgeted) * 100) : null,
                'is_over' => $over,
                // Whether the months were written out decides how the desk describes
                // the figures: a spread is an average, and an average read as a plan
                // tells a merchant something the workspace never promised.
                'is_split' => $budget->lines->isNotEmpty(),
                'monthly' => $monthly,
                'notes' => $budget->notes,
            ];
        }

        ksort($months);

        return [
            'from' => $own ? null : $from->toDateString(),
            'to' => $own ? null : $to->copy()->endOfMonth()->toDateString(),
            'months' => array_keys($months),
            'rows' => $rows,
            'budget' => $planned,
            'actual' => $happened,
            'variance' => $happened - $planned,
        ];
    }

    /**
     * The months of a plan that have already happened. A plan that starts in the
     * future has none yet, which is a true thing to say about it.
     *
     * @return list<Carbon>
     */
    private function elapsedMonths(Budget $budget, Carbon $today): array
    {
        $start = $budget->period_start->copy()->startOfMonth();
        $last = $budget->period_end->copy()->startOfMonth();
        $now = $today->copy()->startOfMonth();

        if ($now->lt($start)) {
            return [];
        }

        $months = [];
        $cursor = $start->copy();

        while ($cursor->lte($last) && $cursor->lte($now)) {
            $months[] = $cursor->copy();
            $cursor->addMonthNoOverflow();
        }

        return $months;
    }

    /**
     * What the account moved over the window, read the way its own report reads
     * it: spending positive on an expense, earning positive on income.
     *
     * @param  array<int, array{debit: int, credit: int}>  $sums
     */
    private function signed(Account $account, array $sums, int $accountId): int
    {
        $line = $sums[$accountId] ?? ['debit' => 0, 'credit' => 0];

        return (int) $account->signedForType((int) $line['debit'], (int) $line['credit']);
    }

    /**
     * The months a plan covers, first day of each.
     *
     * @return list<Carbon>
     */
    private function months(Carbon $from, Carbon $to): array
    {
        $months = [];
        $cursor = $from->copy()->startOfMonth();
        $last = $to->copy()->startOfMonth();

        while ($cursor->lte($last)) {
            $months[] = $cursor->copy();
            $cursor->addMonthNoOverflow();
        }

        return $months;
    }

    /**
     * @return list<array{month: string, amount: int}>
     */
    private function lines(mixed $lines, array $months, Carbon $from, Carbon $to): array
    {
        if (! is_array($lines) || $lines === []) {
            return [];
        }

        $allowed = array_map(static fn (Carbon $month): string => $month->toDateString(), $months);
        $kept = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                throw ValidationException::withMessages(['lines' => 'Every month of a plan needs a month and an amount.']);
            }

            $month = $this->month($line['month'] ?? '', "lines.{$index}.month", 'Every month of a plan needs a month.')->toDateString();
            $amount = max(0, (int) ($line['amount'] ?? 0));

            if (! in_array($month, $allowed, true)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.month" => "{$month} is outside the plan, which runs from {$from->toDateString()} to {$to->toDateString()}.",
                ]);
            }

            if (in_array($month, $seen, true)) {
                throw ValidationException::withMessages(["lines.{$index}.month" => 'That month is already in the plan.']);
            }

            $seen[] = $month;
            $kept[] = ['month' => $month, 'amount' => $amount];
        }

        return $kept;
    }

    private function month(mixed $value, string $field = 'period_start', string $missing = 'Say which months the plan covers.'): Carbon
    {
        $text = trim((string) ($value ?? ''));

        if ($text === '') {
            throw ValidationException::withMessages([$field => $missing]);
        }

        // A plan is written as a year or a month, not a day: 2026 and 2026-04 both
        // mean a stretch of whole months, and the first of the month is where the
        // ledger is read from.
        $normalised = match (true) {
            preg_match('/^\d{4}$/', $text) === 1 => $text.'-01-01',
            preg_match('/^\d{4}-\d{2}$/', $text) === 1 => $text.'-01',
            default => $text,
        };

        try {
            return Carbon::parse($normalised)->startOfMonth();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => "{$text} is not a month or a year."]);
        }
    }
}
