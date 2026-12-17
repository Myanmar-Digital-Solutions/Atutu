<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Bank and wallet feeds, matching and reconciliation.
 *
 * The feed says money moved; the books say why. Matching is the step that turns a
 * statement row into a payment, and reconciliation is the report that shows the
 * two stories still agree.
 */
class BankService
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly JournalService $journals,
        private readonly PaymentService $payments,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addAccount(SuiteWorkspace $workspace, array $attributes): BankAccount
    {
        $kind = (string) ($attributes['kind'] ?? BankAccount::KIND_BANK);

        if (! in_array($kind, BankAccount::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['Choose bank, wallet, cash or gateway.']]);
        }

        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => ['Give the account a name up to 120 characters.']]);
        }

        $chart = $this->chart->ensure($workspace);
        $opening = (int) ($attributes['opening_balance'] ?? 0);
        $openingOn = Carbon::parse((string) ($attributes['opening_balance_on'] ?? now()))->startOfDay();

        $account = BusinessSchema::transaction(function () use ($workspace, $attributes, $kind, $name, $chart, $opening, $openingOn): BankAccount {
            $glCode = match ($kind) {
                BankAccount::KIND_WALLET => ChartOfAccounts::WALLET,
                BankAccount::KIND_CASH => ChartOfAccounts::CASH,
                default => ChartOfAccounts::BANK,
            };

            // A second bank account needs its own ledger line, or the balances of
            // two accounts would be summed into one.
            $glId = $this->glAccount($workspace, $chart, $glCode, $name, $kind);
            $isFirst = ! BankAccount::query()->where('workspace_id', $workspace->id)->exists();

            $account = BankAccount::query()->create([
                'workspace_id' => $workspace->id,
                'name' => $name,
                'bank_name' => $this->text($attributes['bank_name'] ?? null, 120),
                'account_number' => $this->text($attributes['account_number'] ?? null, 60),
                'kind' => $kind,
                'account_id' => $glId,
                'wallet_user_id' => $kind === BankAccount::KIND_WALLET ? $this->walletUser($workspace, $attributes) : null,
                'opening_balance' => $opening,
                'opening_balance_on' => $openingOn,
                'currency' => $workspace->currencyCode(),
                'is_default' => $isFirst,
                'status' => BankAccount::STATUS_ACTIVE,
            ]);

            if ($opening !== 0) {
                $this->journals->post($workspace, [
                    'posted_on' => $openingOn,
                    'reference' => 'OPEN-'.$account->id,
                    'memo' => 'Opening balance for '.$account->name,
                    'source' => Journal::SOURCE_OPENING,
                    'source_key' => 'bank-'.$account->id,
                ], [
                    ['account' => $glId, 'debit' => max(0, $opening), 'credit' => max(0, -$opening)],
                    ['account' => $chart[ChartOfAccounts::OPENING_EQUITY], 'debit' => max(0, -$opening), 'credit' => max(0, $opening)],
                ]);
            }

            return $account->load('account');
        });

        return $account;
    }

    /**
     * Import statement rows. A row that already exists by `external_id` is skipped,
     * which is what makes a retried import harmless.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{imported: int, skipped: int}
     */
    public function import(SuiteWorkspace $workspace, BankAccount $account, array $rows): array
    {
        $imported = 0;
        $skipped = 0;

        foreach (array_values($rows) as $index => $row) {
            $amount = (int) round((float) ($row['amount'] ?? 0));
            $external = $this->text($row['external_id'] ?? null, 80);

            if ($amount === 0) {
                throw ValidationException::withMessages(["rows.{$index}.amount" => ['A feed row cannot be zero.']]);
            }

            if ($external !== null && BankTransaction::query()
                ->where('bank_account_id', $account->id)
                ->where('external_id', $external)
                ->exists()) {
                $skipped++;

                continue;
            }

            BankTransaction::query()->create([
                'workspace_id' => $workspace->id,
                'bank_account_id' => $account->id,
                'occurred_on' => Carbon::parse((string) ($row['occurred_on'] ?? now()))->startOfDay(),
                'description' => $this->text($row['description'] ?? null, 255),
                'reference' => $this->text($row['reference'] ?? null, 80),
                'amount' => $amount,
                'source' => in_array($row['source'] ?? null, [BankTransaction::SOURCE_STATEMENT, BankTransaction::SOURCE_WALLET, BankTransaction::SOURCE_MANUAL], true)
                    ? (string) $row['source']
                    : BankTransaction::SOURCE_STATEMENT,
                'external_id' => $external,
                'status' => BankTransaction::STATUS_UNCLEARED,
            ]);

            $imported++;
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * Attach a feed row to the money it represents.
     *
     * `document` records the payment and applies it, `party` holds the money as an
     * advance, and `ignore` says the row is not a Books event at all.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function match(
        SuiteWorkspace $workspace,
        SuiteMember $actor,
        BankTransaction $row,
        string $mode,
        array $attributes = [],
    ): array {
        if ($row->status === BankTransaction::STATUS_MATCHED) {
            throw ValidationException::withMessages(['row' => ['That feed row is already matched.']]);
        }

        $amount = abs((int) $row->amount);

        return BusinessSchema::transaction(function () use ($workspace, $actor, $row, $mode, $attributes, $amount): array {
            if ($mode === 'ignore') {
                $row->forceFill(['status' => BankTransaction::STATUS_IGNORED])->save();

                return ['row' => $row->fresh(), 'payment' => null];
            }

            if ($mode === 'document') {
                $document = Document::query()
                    ->where('workspace_id', $workspace->id)
                    ->whereKey((int) ($attributes['document_id'] ?? 0))
                    ->first();

                if ($document === null || ! $document->isSettleable()) {
                    throw ValidationException::withMessages(['document_id' => ['Only an open invoice or bill can be matched.']]);
                }

                $payment = $this->payments->record($workspace, $actor, [
                    'kind' => $row->isIncome() ? Payment::KIND_RECEIPT : Payment::KIND_DISBURSEMENT,
                    'party_id' => $document->party_id,
                    'amount' => min($amount, (int) $document->balance),
                    'paid_on' => $row->occurred_on,
                    'method' => $this->methodFor($row),
                    'reference' => $row->reference ?: $row->description,
                    'bank_account_id' => $row->bank_account_id,
                    'bank_transaction_id' => $row->id,
                ], [['document_id' => $document->id, 'amount' => min($amount, (int) $document->balance)]]);

                $row->forceFill([
                    'status' => BankTransaction::STATUS_MATCHED,
                    'matched_document_id' => $document->id,
                    'matched_party_id' => $document->party_id,
                ])->save();

                return ['row' => $row->fresh()->load('matchedDocument'), 'payment' => $payment];
            }

            if ($mode === 'party') {
                $party = Party::query()
                    ->where('workspace_id', $workspace->id)
                    ->whereKey((int) ($attributes['party_id'] ?? 0))
                    ->first();

                if ($party === null) {
                    throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
                }

                $payment = $this->payments->record($workspace, $actor, [
                    'kind' => $row->isIncome() ? Payment::KIND_RECEIPT : Payment::KIND_ADVANCE,
                    'party_id' => $party->id,
                    'amount' => $amount,
                    'paid_on' => $row->occurred_on,
                    'method' => $this->methodFor($row),
                    'reference' => $row->reference ?: $row->description,
                    'bank_account_id' => $row->bank_account_id,
                    'bank_transaction_id' => $row->id,
                ], []);

                $row->forceFill([
                    'status' => BankTransaction::STATUS_MATCHED,
                    'matched_party_id' => $party->id,
                ])->save();

                return ['row' => $row->fresh(), 'payment' => $payment];
            }

            throw ValidationException::withMessages(['mode' => ['Match a feed row to a document, a contact, or ignore it.']]);
        });
    }

    /**
     * Book balance versus statement balance, plus what is still unmatched.
     *
     * @return array{
     *     bank_account: array<string, mixed>,
     *     book_balance: int,
     *     statement_balance: int,
     *     variance: int,
     *     unmatched: list<array<string, mixed>>,
     *     cleared: int,
     * }
     */
    public function reconcile(SuiteWorkspace $workspace, BankAccount $account, ?Carbon $asAt = null): array
    {
        $asAt = $asAt?->copy()->endOfDay() ?? now()->endOfDay();

        $gl = $account->account ?? Account::query()->find($account->account_id);
        $book = $gl === null ? 0 : $this->journals->balance($gl, null, $asAt)['signed'];

        $statement = (int) $account->opening_balance + (int) BankTransaction::query()
            ->where('bank_account_id', $account->id)
            ->whereDate('occurred_on', '<=', $asAt)
            ->sum('amount');

        $unmatched = BankTransaction::query()
            ->where('bank_account_id', $account->id)
            ->where('status', BankTransaction::STATUS_UNCLEARED)
            ->whereDate('occurred_on', '<=', $asAt)
            ->orderBy('occurred_on')
            ->get();

        return [
            'bank_account' => [
                'id' => (int) $account->id,
                'name' => $account->name,
                'kind' => $account->kind,
                'as_at' => $asAt->toDateString(),
            ],
            'book_balance' => $book,
            'statement_balance' => $statement,
            'variance' => $book - $statement,
            'cleared' => (int) BankTransaction::query()
                ->where('bank_account_id', $account->id)
                ->where('status', BankTransaction::STATUS_MATCHED)
                ->count(),
            'unmatched' => $unmatched->map(static fn (BankTransaction $row): array => [
                'id' => (int) $row->id,
                'occurred_on' => $row->occurred_on->toDateString(),
                'description' => $row->description,
                'reference' => $row->reference,
                'amount' => (int) $row->amount,
            ])->all(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function glAccount(SuiteWorkspace $workspace, array $chart, string $code, string $name, string $kind): int
    {
        $onlyOne = in_array($kind, [BankAccount::KIND_WALLET, BankAccount::KIND_CASH], true);

        if ($onlyOne || ! BankAccount::query()->where('workspace_id', $workspace->id)->where('account_id', $chart[$code])->exists()) {
            return (int) $chart[$code];
        }

        $account = Account::query()->create([
            'workspace_id' => $workspace->id,
            'code' => $this->nextBankCode($workspace, $code),
            'name' => $name,
            'type' => Account::TYPE_ASSET,
            'subtype' => 'current_asset',
            'normal_balance' => Account::DEBIT,
            'currency' => $workspace->currencyCode(),
            'is_system' => false,
        ]);

        return (int) $account->id;
    }

    private function nextBankCode(SuiteWorkspace $workspace, string $code): string
    {
        $root = (int) $code;

        for ($suffix = 1; $suffix <= 50; $suffix++) {
            $candidate = (string) ($root + $suffix);

            if (! Account::query()->where('workspace_id', $workspace->id)->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw ValidationException::withMessages(['name' => ['Too many bank accounts to open another.']]);
    }

    private function walletUser(SuiteWorkspace $workspace, array $attributes): ?int
    {
        $userId = (int) ($attributes['wallet_user_id'] ?? $workspace->owner_id ?? 0);

        if ($userId <= 0) {
            throw ValidationException::withMessages(['wallet_user_id' => ['A wallet account must name the Atutu account that holds it.']]);
        }

        return $userId;
    }

    private function methodFor(BankTransaction $row): string
    {
        $kind = $row->bankAccount?->kind ?? BankAccount::KIND_BANK;

        return match ($kind) {
            BankAccount::KIND_WALLET, BankAccount::KIND_GATEWAY => 'wallet',
            BankAccount::KIND_CASH => 'cash',
            default => 'bank',
        };
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
