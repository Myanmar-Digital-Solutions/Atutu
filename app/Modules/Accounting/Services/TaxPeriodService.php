<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\TaxPeriod;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Tax periods and the figures that go on a return.
 *
 * The liability account does the reading: what was credited on it is output tax
 * the merchant collected, what was debited is input tax the merchant paid, and
 * the difference is what is owed. Those are the only two moves a document makes
 * against it, so the period is a real sum and not an approximation of one.
 *
 * Filing freezes the numbers. A filed period keeps the figures the authority was
 * told, and a later filing against the same range is an amendment counted as
 * such — history a merchant can stand behind in an audit.
 */
class TaxPeriodService
{
    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCIES = [self::FREQUENCY_MONTHLY, self::FREQUENCY_QUARTERLY];

    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly JournalService $journals,
    ) {}

    /**
     * The reporting window a date falls in.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function rangeFor(Carbon $date, string $frequency): array
    {
        $frequency = $this->frequency($frequency);
        $start = $date->copy()->startOfMonth();
        $end = $date->copy()->endOfMonth();

        if ($frequency === self::FREQUENCY_QUARTERLY) {
            $firstMonth = (int) floor(((int) $date->month - 1) / 3) * 3 + 1;
            $start = $date->copy()->setMonth($firstMonth, 1)->startOfMonth();
            $end = $start->copy()->addMonths(2)->endOfMonth();
        }

        return [$start->startOfDay(), $end->startOfDay()];
    }

    /**
     * Find the period for a date, or open one, with its figures freshly read.
     */
    public function resolve(SuiteWorkspace $workspace, Carbon $date, string $frequency = self::FREQUENCY_MONTHLY): TaxPeriod
    {
        [$start, $end] = $this->rangeFor($date, $frequency);

        $period = TaxPeriod::query()
            ->where('workspace_id', $workspace->id)
            ->whereDate('start_on', $start->toDateString())
            ->whereDate('end_on', $end->toDateString())
            ->first();

        if ($period !== null) {
            return $this->recompute($workspace, $period);
        }

        $period = TaxPeriod::query()->create([
            'workspace_id' => $workspace->id,
            'start_on' => $start,
            'end_on' => $end,
            'currency' => $this->currency($workspace),
            'status' => TaxPeriod::STATUS_OPEN,
            'created_by' => null,
        ]);

        return $this->recompute($workspace, $period);
    }

    /**
     * Re-read the ledger for an open period. A filed one is a record of what was
     * reported, so its figures are left alone even when the books moved after it.
     */
    public function recompute(SuiteWorkspace $workspace, TaxPeriod $period): TaxPeriod
    {
        if ($period->isFiled()) {
            return $period;
        }

        [$output, $input] = $this->taxSplit($workspace, $period);

        $period->forceFill([
            'output_tax' => $output,
            'input_tax' => $input,
            'net_due' => TaxPeriod::netOf($output, $input),
            'currency' => $period->currency ?: $this->currency($workspace),
        ])->save();

        return $period->fresh();
    }

    /**
     * Send the return. Filing an already-filed period amends it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function file(SuiteWorkspace $workspace, ?SuiteMember $actor, TaxPeriod $period, array $attributes = []): TaxPeriod
    {
        $reference = $this->text($attributes['filing_reference'] ?? null, 80);

        if ($reference === null) {
            throw ValidationException::withMessages(['filing_reference' => ['A return needs the reference the authority gave you.']]);
        }

        $filedOn = isset($attributes['filed_on']) && $attributes['filed_on'] !== ''
            ? Carbon::parse((string) $attributes['filed_on'])->startOfDay()
            : now()->startOfDay();

        if ($filedOn->lt($period->end_on->copy()->startOfDay())) {
            throw ValidationException::withMessages(['filed_on' => ['A period is filed after it ends.']]);
        }

        // An amendment reports against whatever the ledger says now; a first
        // filing reports the figures that were on screen when it was opened.
        $period = $period->fresh();

        if ($period->isFiled()) {
            [$output, $input] = $this->taxSplit($workspace, $period);

            $period->forceFill([
                'output_tax' => $output,
                'input_tax' => $input,
                'net_due' => TaxPeriod::netOf($output, $input),
            ])->save();
        }

        return BusinessSchema::transaction(function () use ($workspace, $actor, $period, $attributes, $reference, $filedOn): TaxPeriod {
            $output = (int) ($attributes['output_tax'] ?? $period->output_tax);
            $input = (int) ($attributes['input_tax'] ?? $period->input_tax);

            if ($output < 0 || $input < 0) {
                throw ValidationException::withMessages(['output_tax' => ['Tax on a return cannot be a negative number.']]);
            }

            $period->forceFill([
                'output_tax' => $output,
                'input_tax' => $input,
                'net_due' => TaxPeriod::netOf($output, $input),
                'currency' => $this->currency($workspace),
                'status' => TaxPeriod::STATUS_FILED,
                'filed_on' => $filedOn,
                'filing_reference' => $reference,
                'reported_tax' => TaxPeriod::netOf($output, $input),
                'filings' => (int) $period->filings + 1,
                'notes' => $this->text($attributes['notes'] ?? $period->notes, 500),
                'filed_by' => $actor?->user_id,
            ])->save();

            return $period->fresh();
        });
    }

    /**
     * Put a period back on the desk: only a mistake the merchant has not yet
     * reported can be reopened, and the figures then start moving with the books.
     */
    public function reopen(SuiteWorkspace $workspace, TaxPeriod $period): TaxPeriod
    {
        if (! $period->isFiled()) {
            return $period;
        }

        $period->forceFill([
            'status' => TaxPeriod::STATUS_OPEN,
            'filed_on' => null,
            'filing_reference' => null,
            'reported_tax' => null,
            'filed_by' => null,
        ])->save();

        return $this->recompute($workspace, $period->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function index(SuiteWorkspace $workspace): array
    {
        $periods = TaxPeriod::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('start_on')
            ->get();

        $open = $periods->filter(static fn (TaxPeriod $period): bool => ! $period->isFiled());

        return [
            'periods' => $periods->map(static fn (TaxPeriod $period): array => self::payload($period))->all(),
            'summary' => [
                'periods' => $periods->count(),
                'filed' => $periods->filter(static fn (TaxPeriod $period): bool => $period->isFiled())->count(),
                'open' => $open->count(),
                'due_now' => (int) $open->sum(static fn (TaxPeriod $period): int => max(0, (int) $period->net_due)),
                'repayment' => (int) $open->sum(static fn (TaxPeriod $period): int => max(0, -(int) $period->net_due)),
            ],
            'frequencies' => self::FREQUENCIES,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(TaxPeriod $period): array
    {
        return [
            'id' => (int) $period->id,
            'start_on' => $period->start_on?->toDateString(),
            'end_on' => $period->end_on?->toDateString(),
            'output_tax' => (int) $period->output_tax,
            'input_tax' => (int) $period->input_tax,
            'net_due' => (int) $period->net_due,
            'reported_tax' => $period->reported_tax === null ? null : (int) $period->reported_tax,
            'filings' => (int) $period->filings,
            'currency' => $period->currency,
            'status' => $period->status,
            'filed_on' => $period->filed_on?->toDateString(),
            'filing_reference' => $period->filing_reference,
            'notes' => $period->notes,
            'is_amended' => (int) $period->filings > 1,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function taxSplit(SuiteWorkspace $workspace, TaxPeriod $period): array
    {
        $account = Account::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', ChartOfAccounts::TAX_PAYABLE)
            ->first() ?? $this->chart->find($workspace, ChartOfAccounts::TAX_PAYABLE);

        if ($account === null) {
            return [0, 0];
        }

        $sums = $this->journals->balance($account, $period->start_on, $period->end_on->copy()->endOfDay());

        return [max(0, (int) $sums['credit']), max(0, (int) $sums['debit'])];
    }

    private function frequency(string $frequency): string
    {
        if (! in_array($frequency, self::FREQUENCIES, true)) {
            throw ValidationException::withMessages(['frequency' => ['File monthly or quarterly.']]);
        }

        return $frequency;
    }

    private function currency(SuiteWorkspace $workspace): string
    {
        return $workspace->currencyCode();
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
