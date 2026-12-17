<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Wallet\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The only way anything enters the Books ledger.
 *
 * Two rules are enforced here and nowhere else: a posting must balance to the ATT
 * before it is stored, and a posted journal is never edited — it is reversed.
 * That is what makes the reports trustworthy without a second copy of the numbers.
 */
class JournalService
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly SuiteContext $context,
    ) {}

    /**
     * @param  array{posted_on?: string, reference?: string|null, memo?: string|null, source?: string, source_key?: string|null, created_by?: int|null, status?: string}  $attributes
     * @param  list<array{account: string|int, debit?: int|string, credit?: int|string, memo?: string|null, party?: Model|null}>  $lines
     */
    public function post(SuiteWorkspace $workspace, array $attributes, array $lines): Journal
    {
        $resolved = $this->resolveLines($workspace, $lines);

        if (count($resolved) < 2) {
            throw ValidationException::withMessages([
                'lines' => ['A journal needs at least two account lines.'],
            ]);
        }

        $debit = array_sum(array_column($resolved, 'debit'));
        $credit = array_sum(array_column($resolved, 'credit'));
        $label = Money::label($workspace->currencyCode());

        if ($debit !== $credit) {
            throw ValidationException::withMessages([
                'lines' => ['A journal must balance: debits ('.$debit.' '.$label.') and credits ('.$credit.' '.$label.') differ.'],
            ]);
        }

        if ($debit <= 0) {
            throw ValidationException::withMessages(['lines' => ['A journal must move at least 1 '.$label.'.']]);
        }

        $postedOn = $this->assertPostingDate($workspace, $attributes['posted_on'] ?? now());

        $journal = BusinessSchema::transaction(function () use ($workspace, $attributes, $resolved, $postedOn): Journal {
            $journal = Journal::query()->create([
                'workspace_id' => $workspace->id,
                'posted_on' => $postedOn,
                'reference' => $this->text($attributes['reference'] ?? null, 60),
                'memo' => $this->text($attributes['memo'] ?? null, 255),
                'status' => $attributes['status'] ?? Journal::STATUS_POSTED,
                'source' => $attributes['source'] ?? Journal::SOURCE_MANUAL,
                'source_key' => $this->text($attributes['source_key'] ?? null, 80),
                'created_by' => $attributes['created_by'] ?? null,
                'posted_at' => ($attributes['status'] ?? Journal::STATUS_POSTED) === Journal::STATUS_POSTED ? now() : null,
            ]);

            foreach ($resolved as $line) {
                JournalLine::query()->create([
                    'journal_id' => $journal->id,
                    'account_id' => $line['account']->id,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'memo' => $line['memo'],
                    'party_type' => $line['party'] === null ? null : $line['party']::class,
                    'party_id' => $line['party']?->getKey(),
                ]);
            }

            return $journal;
        });

        return $journal->load('lines.account');
    }

    /**
     * Post once per external event. A replayed wallet feed or a retried request
     * finds the journal that already exists instead of stacking a second copy.
     */
    public function idempotent(SuiteWorkspace $workspace, string $source, string $sourceKey, array $attributes, array $lines): Journal
    {
        $existing = Journal::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', $source)
            ->where('source_key', $sourceKey)
            ->first();

        if ($existing !== null) {
            return $existing->load('lines.account');
        }

        return $this->post(
            $workspace,
            array_merge($attributes, ['source' => $source, 'source_key' => $sourceKey]),
            $lines,
        );
    }

    /**
     * Reverse a posting by storing an equal and opposite one, never by deleting.
     */
    public function void(SuiteWorkspace $workspace, Journal $journal, ?int $userId = null, ?string $memo = null): Journal
    {
        if ($journal->status === Journal::STATUS_VOID) {
            throw ValidationException::withMessages(['journal' => ['That journal is already void.']]);
        }

        if ($journal->reversals()->exists()) {
            throw ValidationException::withMessages(['journal' => ['That journal has already been reversed.']]);
        }

        $lines = $journal->lines()->get()->map(fn (JournalLine $line): array => [
            'account' => (int) $line->account_id,
            'debit' => (int) $line->credit,
            'credit' => (int) $line->debit,
            'memo' => $line->memo,
            'party' => $line->party_type === null ? null : $line->party,
        ])->all();

        return BusinessSchema::transaction(function () use ($workspace, $journal, $userId, $memo, $lines): Journal {
            $reversal = $this->post($workspace, [
                'posted_on' => now()->toDateString(),
                'memo' => $memo ?: 'Reversal of '.$journal->reference,
                'source' => Journal::SOURCE_MANUAL,
                'created_by' => $userId,
                'reference' => 'RV-'.$journal->id,
            ], $lines);

            $reversal->forceFill(['reverses_journal_id' => $journal->id])->save();
            $journal->forceFill(['status' => Journal::STATUS_VOID])->save();

            return $reversal;
        });
    }

    /**
     * Debit and credit totals for one account, optionally over a date window.
     *
     * @return array{debit: int, credit: int, signed: int}
     */
    public function balance(Account $account, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $query = JournalLine::query()
            ->join('accounting_journals', 'accounting_journals.id', '=', 'accounting_journal_lines.journal_id')
            ->where('accounting_journals.workspace_id', $account->workspace_id)
            ->where('accounting_journals.status', Journal::STATUS_POSTED)
            ->whereNull('accounting_journals.reverses_journal_id')
            ->where('accounting_journal_lines.account_id', $account->id);

        if ($from !== null) {
            $query->whereDate('accounting_journals.posted_on', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('accounting_journals.posted_on', '<=', $to);
        }

        $totals = $query->selectRaw('coalesce(sum(accounting_journal_lines.debit), 0) as debit, coalesce(sum(accounting_journal_lines.credit), 0) as credit')->first();

        $debit = (int) ($totals->debit ?? 0);
        $credit = (int) ($totals->credit ?? 0);

        return [
            'debit' => $debit,
            'credit' => $credit,
            'signed' => $account->signedBalance($debit, $credit),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{account: Account, debit: int, credit: int, memo: string|null, party: Model|null}>
     */
    private function resolveLines(SuiteWorkspace $workspace, array $lines): array
    {
        $chart = $this->chart->ensure($workspace);
        $resolved = [];

        foreach (array_values($lines) as $index => $line) {
            $key = is_int($line['account'] ?? null)
                ? $line['account']
                : ($chart[(string) ($line['account'] ?? '')] ?? null);

            $account = $key === null
                ? null
                : Account::query()->whereKey($key)->where('workspace_id', $workspace->id)->first();

            if ($account === null || $account->is_archived) {
                throw ValidationException::withMessages([
                    "lines.{$index}.account" => ['Unknown or archived account in this workspace.'],
                ]);
            }

            $debit = max(0, (int) ($line['debit'] ?? 0));
            $credit = max(0, (int) ($line['credit'] ?? 0));

            if ($debit === 0 && $credit === 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Each journal line needs a debit or a credit amount.'],
                ]);
            }

            if ($debit > 0 && $credit > 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['A journal line is either a debit or a credit, not both.'],
                ]);
            }

            $resolved[] = [
                'account' => $account,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $this->text($line['memo'] ?? null, 255),
                'party' => $line['party'] ?? null,
            ];
        }

        return $resolved;
    }

    private function assertPostingDate(SuiteWorkspace $workspace, mixed $postedOn): CarbonInterface
    {
        $date = $postedOn instanceof CarbonInterface
            ? $postedOn
            : Carbon::parse((string) $postedOn);

        $lock = (string) ($this->context->settings(SuiteApps::BOOKS, ['lock_before' => null])['lock_before'] ?? '');

        if ($lock !== '' && $date->lt(Carbon::parse($lock)->addDay())) {
            throw ValidationException::withMessages([
                'posted_on' => ['Books is locked through '.$lock.'. Unlock the period before posting into it.'],
            ]);
        }

        return $date;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
