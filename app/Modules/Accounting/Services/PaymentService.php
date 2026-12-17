<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Models\PaymentAllocation;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\SequenceService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Money that actually moved, and how it settles the documents.
 *
 * Books records the movement; the Atutu wallet stays the authority on whether the
 * balance changed (ADR-005). A payment is therefore a claim about cash that the
 * bank or wallet feed later confirms during reconciliation.
 */
class PaymentService
{
    private const PREFIXES = [
        Payment::KIND_RECEIPT => 'RCPT',
        Payment::KIND_DISBURSEMENT => 'PAYM',
        Payment::KIND_REFUND => 'RFD',
        Payment::KIND_ADVANCE => 'ADV',
    ];

    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccounts $chart,
        private readonly DocumentService $documents,
        private readonly SequenceService $sequences,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{document_id?: int|string, amount?: int|string}>  $allocations
     */
    public function record(SuiteWorkspace $workspace, ?SuiteMember $actor, array $attributes, array $allocations = []): Payment
    {
        $kind = (string) ($attributes['kind'] ?? Payment::KIND_RECEIPT);

        if (! in_array($kind, Payment::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['Unknown payment type.']]);
        }

        $amount = (int) ($attributes['amount'] ?? 0);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => ['A payment must be at least 1 '.$this->currencyLabel($workspace).'.']]);
        }

        $method = (string) ($attributes['method'] ?? 'bank');

        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => ['Choose cash, bank, wallet or card.']]);
        }

        $party = $this->resolveParty($workspace, $attributes['party_id'] ?? null, $kind);
        $account = $this->cashAccount($workspace, $attributes);
        $paidOn = Carbon::parse((string) ($attributes['paid_on'] ?? now()))->startOfDay();

        $applied = $this->resolveAllocations($workspace, $kind, $party, $allocations, $amount);
        $unapplied = $amount - array_sum(array_column($applied, 'amount'));

        if ($unapplied < 0) {
            throw ValidationException::withMessages([
                'allocations' => ['More is allocated to documents than the payment holds.'],
            ]);
        }

        if ($unapplied > 0 && $kind === Payment::KIND_DISBURSEMENT) {
            throw ValidationException::withMessages([
                'allocations' => ['A vendor payment must be applied to bills. Take the money as an advance instead.'],
            ]);
        }

        if ($kind === Payment::KIND_REFUND && $unapplied > $this->advanceBalance($workspace, $party)) {
            throw ValidationException::withMessages([
                'amount' => [$party->name.' holds only '.$this->advanceBalance($workspace, $party).' '.$this->currencyLabel($workspace).' of credit.'],
            ]);
        }

        $payment = BusinessSchema::transaction(function () use ($workspace, $actor, $attributes, $kind, $method, $party, $account, $paidOn, $amount, $applied): Payment {
            $payment = Payment::query()->create([
                'workspace_id' => $workspace->id,
                'kind' => $kind,
                'status' => Payment::STATUS_RECORDED,
                'party_id' => $party->id,
                'number' => $this->nextNumber($workspace, $kind),
                'amount' => $amount,
                'paid_on' => $paidOn,
                'method' => $method,
                'reference' => $this->text($attributes['reference'] ?? null, 80),
                'notes' => $this->text($attributes['notes'] ?? null, 500),
                'account_id' => $account->id,
                'bank_transaction_id' => $attributes['bank_transaction_id'] ?? null,
                'created_by' => $actor?->user_id,
            ]);

            foreach ($applied as $line) {
                PaymentAllocation::query()->create([
                    'payment_id' => $payment->id,
                    'document_id' => $line['document']->id,
                    'amount' => $line['amount'],
                ]);
            }

            $journal = $this->postJournal($workspace, $payment, $account, $applied, $actor?->user_id);
            $payment->forceFill(['journal_id' => $journal->id])->save();

            foreach ($applied as $line) {
                $this->documents->settle($line['document']->fresh());
            }

            return $payment->fresh()->load('allocations.document', 'party', 'account');
        });

        return $payment;
    }

    /**
     * Withdraw a payment: reverse its journal, release the allocations, and let
     * every document it touched fall back to what it owed before.
     */
    public function void(SuiteWorkspace $workspace, Payment $payment, ?int $userId = null): Payment
    {
        if ($payment->status === Payment::STATUS_VOID) {
            return $payment;
        }

        $documents = $payment->allocations()->with('document')->get();

        BusinessSchema::transaction(function () use ($workspace, $payment, $documents, $userId): void {
            if ($payment->journal_id !== null) {
                $journal = Journal::query()->find($payment->journal_id);

                if ($journal !== null && $journal->status !== Journal::STATUS_VOID) {
                    $this->journals->void($workspace, $journal, $userId, 'Voided payment '.$payment->number);
                }
            }

            PaymentAllocation::query()->where('payment_id', $payment->id)->delete();
            $payment->forceFill(['status' => Payment::STATUS_VOID])->save();

            foreach ($documents as $allocation) {
                if ($allocation->document !== null) {
                    $this->documents->settle($allocation->document);
                }
            }
        });

        return $payment->fresh();
    }

    /**
     * Unclaimed money a customer has paid in, per party: credits minus debits on
     * the advances account for that contact.
     */
    public function advanceBalance(SuiteWorkspace $workspace, Party $party): int
    {
        $account = $this->chart->find($workspace, ChartOfAccounts::ADVANCES);

        if ($account === null) {
            return 0;
        }

        $row = JournalLine::query()
            ->join('accounting_journals', 'accounting_journals.id', '=', 'accounting_journal_lines.journal_id')
            ->where('accounting_journals.workspace_id', $workspace->id)
            ->where('accounting_journals.status', Journal::STATUS_POSTED)
            ->whereNull('accounting_journals.reverses_journal_id')
            ->where('accounting_journal_lines.account_id', $account->id)
            ->where('accounting_journal_lines.party_type', $party::class)
            ->where('accounting_journal_lines.party_id', $party->id)
            ->selectRaw('coalesce(sum(credit), 0) as credit, coalesce(sum(debit), 0) as debit')
            ->first();

        return max(0, (int) ($row->credit ?? 0) - (int) ($row->debit ?? 0));
    }

    private function resolveParty(SuiteWorkspace $workspace, mixed $partyId, string $kind): Party
    {
        $party = Party::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $partyId)
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        return $party;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function cashAccount(SuiteWorkspace $workspace, array $attributes): Account
    {
        $chart = $this->chart->ensure($workspace);
        $method = (string) ($attributes['method'] ?? 'bank');

        $bankAccountId = (int) ($attributes['bank_account_id'] ?? 0);

        if ($bankAccountId > 0) {
            $bank = BankAccount::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey($bankAccountId)
                ->where('status', BankAccount::STATUS_ACTIVE)
                ->first();

            if ($bank === null) {
                throw ValidationException::withMessages(['bank_account_id' => ['No such bank account in this workspace.']]);
            }

            if ($bank->account_id !== null) {
                $account = Account::query()->find($bank->account_id);

                if ($account !== null) {
                    return $account;
                }
            }
        }

        $code = match ($method) {
            'cash' => ChartOfAccounts::CASH,
            'wallet' => ChartOfAccounts::WALLET,
            default => ChartOfAccounts::BANK,
        };

        return Account::query()->findOrFail($chart[$code]);
    }

    /**
     * @param  list<array<string, mixed>>  $allocations
     * @return list<array{document: Document, amount: int}>
     */
    private function resolveAllocations(
        SuiteWorkspace $workspace,
        string $kind,
        Party $party,
        array $allocations,
        int $amount,
    ): array {
        $resolved = [];
        $remaining = $amount;

        foreach (array_values($allocations) as $index => $line) {
            $document = Document::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey((int) ($line['document_id'] ?? 0))
                ->first();

            if ($document === null || ! $document->isSettleable()) {
                throw ValidationException::withMessages([
                    "allocations.{$index}" => ['Only an open invoice, bill or credit note can be paid against.'],
                ]);
            }

            if ((int) $document->party_id !== (int) $party->id) {
                throw ValidationException::withMessages([
                    "allocations.{$index}" => ['That document belongs to a different contact.'],
                ]);
            }

            if (! $this->kindMatchesDocument($kind, $document)) {
                throw ValidationException::withMessages([
                    "allocations.{$index}" => ['A '.$kind.' cannot be applied to a '.$document->kind.' going the other way.'],
                ]);
            }

            $want = isset($line['amount']) ? (int) $line['amount'] : $remaining;
            $apply = min($want, (int) $document->balance, $remaining);

            if ($apply <= 0) {
                throw ValidationException::withMessages([
                    "allocations.{$index}.amount" => ['Choose an amount that still owes.'],
                ]);
            }

            $remaining -= $apply;
            $resolved[] = ['document' => $document, 'amount' => $apply];
        }

        return $resolved;
    }

    private function kindMatchesDocument(string $kind, Document $document): bool
    {
        return match ($kind) {
            Payment::KIND_RECEIPT => $document->isSalesSide(),
            Payment::KIND_DISBURSEMENT => ! $document->isSalesSide(),
            default => false,
        };
    }

    /**
     * @param  list<array{document: Document, amount: int}>  $applied
     */
    private function postJournal(
        SuiteWorkspace $workspace,
        Payment $payment,
        Account $cash,
        array $applied,
        ?int $userId,
    ): Journal {
        $chart = $this->chart->ensure($workspace);
        $amount = (int) $payment->amount;
        $allocated = array_sum(array_column($applied, 'amount'));
        $unapplied = $amount - $allocated;
        $party = $payment->party;

        $lines = match ($payment->kind) {
            // Cash in from a customer: the bank grows, the receivable shrinks, and
            // anything not applied sits as money we hold for them.
            Payment::KIND_RECEIPT => array_merge(
                $allocated > 0
                    ? [['account' => $chart[ChartOfAccounts::RECEIVABLE], 'credit' => $allocated, 'memo' => 'Settled by '.$payment->number, 'party' => $party]]
                    : [],
                $unapplied > 0
                    ? [['account' => $chart[ChartOfAccounts::ADVANCES], 'credit' => $unapplied, 'memo' => 'Held for '.$party->name, 'party' => $party]]
                    : [],
                [['account' => (int) $cash->id, 'debit' => $amount, 'memo' => $payment->number]],
            ),
            // Money paid in before a bill exists still belongs to the supplier.
            Payment::KIND_ADVANCE => [
                ['account' => $chart[ChartOfAccounts::ADVANCES], 'credit' => $amount, 'memo' => 'Advance from '.$party->name, 'party' => $party],
                ['account' => (int) $cash->id, 'debit' => $amount, 'memo' => $payment->number],
            ],
            // Cash out for a bill: the payable shrinks as the bank does.
            Payment::KIND_DISBURSEMENT => [
                ['account' => $chart[ChartOfAccounts::PAYABLE], 'debit' => $amount, 'memo' => 'Paid by '.$payment->number, 'party' => $party],
                ['account' => (int) $cash->id, 'credit' => $amount, 'memo' => $payment->number],
            ],
            // Handing back credit the customer never used.
            default => [
                ['account' => $chart[ChartOfAccounts::ADVANCES], 'debit' => $amount, 'memo' => 'Refunded to '.$party->name, 'party' => $party],
                ['account' => (int) $cash->id, 'credit' => $amount, 'memo' => $payment->number],
            ],
        };

        return $this->journals->post($workspace, [
            'posted_on' => $payment->paid_on,
            'reference' => $payment->number,
            'memo' => ucfirst($payment->kind).' '.$payment->number.' · '.$party->name,
            'source' => Journal::SOURCE_PAYMENT,
            'source_key' => (string) $payment->id,
            'created_by' => $userId,
        ], $lines);
    }

    /**
     * Drawn from the workspace counter rather than from the stored rows, so two
     * receipts recorded in the same second cannot be given the same number.
     */
    private function nextNumber(SuiteWorkspace $workspace, string $kind): string
    {
        $prefix = self::PREFIXES[$kind].'-';

        $next = $this->sequences->allocate(
            $workspace,
            'accounting.payments.'.$kind,
            fn (): int => $this->highestStored($workspace, $kind, $prefix),
        );

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function highestStored(SuiteWorkspace $workspace, string $kind, string $prefix): int
    {
        return Payment::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', $kind)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number')
            ->reduce(
                static fn (int $carry, string $number): int => max($carry, (int) substr($number, strlen($prefix))),
                0,
            );
    }

    private function currencyLabel(SuiteWorkspace $workspace): string
    {
        return Money::label($workspace->currencyCode());
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
