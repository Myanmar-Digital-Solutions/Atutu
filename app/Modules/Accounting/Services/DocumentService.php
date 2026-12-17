<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentEvent;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Models\PaymentAllocation;
use App\Modules\Accounting\Models\PriceList;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Services\SequenceService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Estimates, invoices, bills and credit notes: what they are worth, when they
 * become real in the ledger, and how they are numbered.
 *
 * A draft document touches nothing. Only `issue` posts, and an issued document is
 * corrected by a credit note rather than by editing history.
 */
class DocumentService
{
    private const PREFIXES = [
        Document::KIND_ESTIMATE => 'EST',
        Document::KIND_INVOICE => 'INV',
        Document::KIND_BILL => 'BILL',
        Document::KIND_CREDIT_NOTE => 'CN',
        Document::KIND_ORDER => 'PO',
        Document::KIND_EXPENSE => 'EXP',
        Document::KIND_DEBIT_NOTE => 'DN',
        Document::KIND_RETAINER => 'RTN',
    ];

    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccounts $chart,
        private readonly SequenceService $sequences,
        private readonly AutomationService $automations,
        private readonly CustomFieldService $customFields,
        private readonly DocumentCommunicationService $communication,
        private readonly PriceListService $priceLists,
        private readonly StockService $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     */
    public function create(SuiteWorkspace $workspace, ?SuiteMember $actor, array $attributes, array $items): Document
    {
        $kind = (string) ($attributes['kind'] ?? Document::KIND_INVOICE);

        if (! in_array($kind, Document::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['Unknown document type.']]);
        }

        $party = $this->resolveParty($workspace, $attributes['party_id'] ?? null, $kind);
        $direction = $this->directionFor($kind, $party);
        $items = $this->priceLists->apply(
            $workspace,
            $attributes['price_list_id'] ?? null,
            $party?->id,
            $attributes['issue_date'] ?? now(),
            $items,
            $direction,
        );
        $items = $this->applyCatalogue($workspace, $items, $direction);

        $document = BusinessSchema::transaction(function () use ($workspace, $actor, $attributes, $items, $kind, $party, $direction): Document {
            $totals = $this->totals($workspace, $items, (int) ($attributes['discount'] ?? 0));

            $document = Document::query()->create([
                'workspace_id' => $workspace->id,
                'kind' => $kind,
                'direction' => $direction,
                'number' => $this->nextNumber($workspace, $kind),
                'party_id' => $party?->id,
                'paid_account_id' => $this->paidAccount($workspace, $attributes['paid_account_id'] ?? null),
                'price_list_id' => $this->priceListId($workspace, $attributes['price_list_id'] ?? null),
                'status' => Document::STATUS_DRAFT,
                'issue_date' => $this->date($attributes['issue_date'] ?? now()),
                'due_date' => $this->dueDate($attributes, $party),
                'reference' => $this->text($attributes['reference'] ?? null, 80),
                'currency' => $workspace->currencyCode(),
                'notes' => $this->text($attributes['notes'] ?? null, 1000),
                'created_by' => $actor?->user_id,
                ...$totals,
            ]);

            $this->replaceItems($workspace, $document, $items);

            return $document->load('items.taxRate', 'party');
        });

        $this->automations->record($workspace, SuiteSubjects::DOCUMENT, (int) $document->id, true);

        return $document;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $items
     */
    public function update(SuiteWorkspace $workspace, Document $document, array $attributes, ?array $items = null): Document
    {
        $this->assertDraft($document, 'edit');
        $this->customFields->assertAnswered($workspace, SuiteSubjects::DOCUMENT, (int) $document->id);
        $items = $items === null
            ? null
            : $this->applyCatalogue($workspace, $items, $document->direction);

        BusinessSchema::transaction(function () use ($workspace, $document, $attributes, $items): void {
            $party = array_key_exists('party_id', $attributes)
                ? $this->resolveParty($workspace, $attributes['party_id'], $document->kind)
                : $document->party;

            $lines = $items ?? $document->items->map(static fn (DocumentItem $item): array => $item->asLine())->all();

            $document->fill([
                'party_id' => $party?->id,
                'paid_account_id' => array_key_exists('paid_account_id', $attributes)
                    ? $this->paidAccount($workspace, $attributes['paid_account_id'])
                    : $document->paid_account_id,
                'price_list_id' => array_key_exists('price_list_id', $attributes)
                    ? $this->priceListId($workspace, $attributes['price_list_id'])
                    : $document->price_list_id,
                'issue_date' => $this->date($attributes['issue_date'] ?? $document->issue_date),
                'due_date' => array_key_exists('due_date', $attributes)
                    ? $this->dateOrNull($attributes['due_date'])
                    : $document->due_date,
                'reference' => array_key_exists('reference', $attributes)
                    ? $this->text($attributes['reference'], 80)
                    : $document->reference,
                'notes' => array_key_exists('notes', $attributes)
                    ? $this->text($attributes['notes'], 1000)
                    : $document->notes,
                ...$this->totals($workspace, $lines, (int) ($attributes['discount'] ?? $document->discount)),
            ]);

            $document->save();

            if ($items !== null) {
                $this->replaceItems($workspace, $document, $items);
            }
        });

        $this->automations->record($workspace, SuiteSubjects::DOCUMENT, (int) $document->id, false);

        return $document->fresh()->load('items.taxRate', 'party');
    }

    /**
     * Make the document real: post its journal and open the receivable or payable.
     */
    public function issue(SuiteWorkspace $workspace, Document $document, ?int $userId = null): Document
    {
        if ($document->status !== Document::STATUS_DRAFT) {
            throw ValidationException::withMessages(['document' => ['Only a draft document can be issued.']]);
        }

        $document->loadMissing('items.taxRate', 'party');

        if ($document->items->isEmpty()) {
            throw ValidationException::withMessages(['items' => ['Add at least one line before issuing.']]);
        }

        if ((int) $document->grand_total <= 0 && ! $document->isReversal()) {
            throw ValidationException::withMessages(['items' => ['A document with no value cannot be issued.']]);
        }

        if ($document->isExpense() && $document->paid_account_id === null) {
            throw ValidationException::withMessages([
                'paid_account_id' => ['Say which account this expense was paid from before issuing it.'],
            ]);
        }

        $journal = $this->postJournal($workspace, $document, $userId);

        // An expense is not owed to anybody once it is real — the money has
        // already left — so it opens and closes in the same breath.
        $settles = $document->settlesOnIssue();

        $document->forceFill([
            'status' => $document->isEstimate()
                ? Document::STATUS_SENT
                : ($settles ? Document::STATUS_PAID : Document::STATUS_ISSUED),
            'journal_id' => $journal?->id,
            'balance' => $settles || $journal === null ? 0 : (int) $document->grand_total,
            'amount_paid' => $settles ? (int) $document->grand_total : (int) $document->amount_paid,
            'mailed_at' => $document->isEstimate() ? now() : $document->mailed_at,
        ])->save();

        $fresh = $document->fresh();
        $this->stock->forDocument($workspace, $document, $userId);
        $this->communication->record($fresh, DocumentEvent::KIND_ISSUED, ['created_by' => $userId]);

        return $fresh->load('journal.lines');
    }

    /**
     * Withdraw an issued document. Anything already paid must be credited back
     * first, so a void never strands a payment against a dead document.
     */
    public function void(SuiteWorkspace $workspace, Document $document, ?int $userId = null): Document
    {
        if ($document->status === Document::STATUS_VOID) {
            return $document;
        }

        if ((int) $document->amount_paid > 0) {
            throw ValidationException::withMessages([
                'document' => ['This document is already part-paid. Issue a credit note instead of voiding it.'],
            ]);
        }

        BusinessSchema::transaction(function () use ($workspace, $document, $userId): void {
            if ($document->journal_id !== null) {
                $journal = Journal::query()->find($document->journal_id);

                if ($journal !== null && $journal->status !== Journal::STATUS_VOID) {
                    $this->journals->void($workspace, $journal, $userId, 'Voided '.$document->number);
                }
            }

            $document->forceFill(['status' => Document::STATUS_VOID, 'voided_at' => now(), 'balance' => 0])->save();

            // The goods move back the way they came, as its own pair of rows: a
            // withdrawn invoice did happen on the day it was issued, and the
            // shelf today is that day plus the correction.
            $this->stock->reverseDocument($workspace, $document, $userId);

            $this->communication->record($document, DocumentEvent::KIND_VOIDED, ['created_by' => $userId]);
        });

        return $document->fresh();
    }

    /**
     * Issue a note against a document, reducing what is owed.
     *
     * A credit note reverses an invoice and a debit note reverses a bill; which
     * one is right is decided by the side the original sits on, not by whoever
     * asked, because a note on the wrong side would inflate a balance instead of
     * shrinking it.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $items
     */
    public function note(
        SuiteWorkspace $workspace,
        Document $original,
        ?SuiteMember $actor,
        array $attributes = [],
        ?array $items = null,
    ): Document {
        if (! in_array($original->kind, [Document::KIND_INVOICE, Document::KIND_RETAINER, Document::KIND_BILL], true)) {
            throw ValidationException::withMessages([
                'document' => ['Notes are raised against an invoice, a retainer or a bill.'],
            ]);
        }

        if (! $original->isOpen() && $original->status !== Document::STATUS_PAID) {
            throw ValidationException::withMessages(['document' => ['That document is not open for a note.']]);
        }

        $kind = $original->isSalesSide() ? Document::KIND_CREDIT_NOTE : Document::KIND_DEBIT_NOTE;
        $wording = $kind === Document::KIND_DEBIT_NOTE ? 'Returned against' : 'Credit for';
        $lines = $items ?? [[
            'description' => $wording.' '.$original->number,
            'quantity' => 1,
            'unit_price' => (int) $original->balance,
        ]];

        $note = $this->create($workspace, $actor, [
            'kind' => $kind,
            'party_id' => $original->party_id,
            'issue_date' => $attributes['issue_date'] ?? now(),
            'reference' => $original->number,
            'notes' => $attributes['notes'] ?? null,
            'discount' => 0,
        ], $lines);

        $note->forceFill([
            'direction' => $original->direction,
            'reverses_document_id' => $original->id,
        ])->save();

        $note = $this->issue($workspace, $note->fresh(), $actor?->user_id);

        $this->settle($original->fresh());

        return $note;
    }

    /**
     * Record the customer's answer to an estimate. Only a sent estimate can be
     * answered, and only an accepted one may become an invoice.
     */
    public function decide(Document $estimate, bool $accepted): Document
    {
        if (! $estimate->isEstimate()) {
            throw ValidationException::withMessages(['document' => ['Only an estimate has a yes or no answer.']]);
        }

        if (! in_array($estimate->status, [Document::STATUS_SENT, Document::STATUS_ACCEPTED, Document::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages(['document' => ['Send the estimate before recording the customer\'s answer.']]);
        }

        $estimate->forceFill([
            'status' => $accepted ? Document::STATUS_ACCEPTED : Document::STATUS_REJECTED,
        ])->save();

        return $estimate->fresh();
    }

    /**
     * Turn an accepted estimate into an invoice without re-keying the lines.
     */
    public function convert(SuiteWorkspace $workspace, Document $estimate, ?SuiteMember $actor): Document
    {
        if (! $estimate->isEstimate()) {
            throw ValidationException::withMessages(['document' => ['Only an estimate can be converted.']]);
        }

        if ($estimate->status !== Document::STATUS_ACCEPTED) {
            throw ValidationException::withMessages(['document' => ['The customer must accept the estimate first.']]);
        }

        $invoice = $this->create($workspace, $actor, [
            'kind' => Document::KIND_INVOICE,
            'party_id' => $estimate->party_id,
            'issue_date' => now()->toDateString(),
            'due_date' => $estimate->due_date?->toDateString(),
            'reference' => $estimate->number,
            'discount' => (int) $estimate->discount,
            'notes' => $estimate->notes,
        ], $estimate->items->map(static fn (DocumentItem $item): array => $item->asLine())->all());

        $this->issue($workspace, $invoice, $actor?->user_id);

        return $invoice;
    }

    /**
     * Recompute what a document has been paid and what it still owes.
     */
    public function settle(Document $document): Document
    {
        $paid = (int) PaymentAllocation::query()
            ->where('document_id', $document->id)
            ->whereHas('payment', static fn ($query) => $query->where('status', Payment::STATUS_RECORDED))
            ->sum('amount');

        // A note reduces what is owed without any money moving, so it is
        // counted beside the payments rather than as one.
        $credited = (int) Document::query()
            ->where('reverses_document_id', $document->id)
            ->whereIn('kind', [Document::KIND_CREDIT_NOTE, Document::KIND_DEBIT_NOTE])
            ->where('status', '!=', Document::STATUS_VOID)
            ->sum('grand_total');

        $balance = max(0, (int) $document->grand_total - $paid - $credited);

        $status = $document->status;

        if (in_array($document->status, [...Document::OPEN_STATUSES, Document::STATUS_PAID], true)) {
            // Nothing has been applied any more, so the document goes back to how it
            // reads when it is first issued — a voided payment must not leave it paid.
            $open = $document->isEstimate() ? Document::STATUS_SENT : Document::STATUS_ISSUED;

            $status = match (true) {
                $balance <= 0 => Document::STATUS_PAID,
                $paid + $credited > 0 => Document::STATUS_PARTIAL,
                $document->isOverdue() => Document::STATUS_OVERDUE,
                default => $open,
            };
        }

        $wasPaid = $document->status === Document::STATUS_PAID;

        $document->forceFill([
            'amount_paid' => $paid,
            'balance' => $balance,
            'status' => $status,
        ])->save();

        // The day a debt closed is worth recording once, not every time the
        // balance is re-derived afterwards.
        if (! $wasPaid && $status === Document::STATUS_PAID) {
            $this->communication->record($document, DocumentEvent::KIND_PAID);
        }

        return $document->fresh();
    }

    /**
     * Sweep the open documents whose due date has passed.
     */
    public function markOverdue(SuiteWorkspace $workspace): int
    {
        $due = Document::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', [...Document::RECEIVABLE_KINDS, ...Document::PAYABLE_KINDS])
            ->whereIn('status', [Document::STATUS_ISSUED, Document::STATUS_SENT, Document::STATUS_PARTIAL])
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->startOfDay())
            ->get();

        foreach ($due as $document) {
            $document->forceFill(['status' => Document::STATUS_OVERDUE])->save();
        }

        return $due->count();
    }

    /**
     * The maths above in one sentence, for a screen or the built-in guide that has
     * to explain a total instead of only printing it. Kept beside the code so the
     * two cannot tell different stories.
     */
    public static function totalsRule(): string
    {
        return 'A line is quantity × unit price, rounded down to a whole unit. A discount is capped at the subtotal and taken off first; each line then pays its own tax on its share of that discounted base (line × net ÷ subtotal, rounded down, then the rate), and the grand total is the discounted base plus every line’s tax. Amounts are whole units of the workspace currency, and a Kyat price settles against an ATT wallet as the same number.';
    }

    /**
     * Line maths: net of discount, tax on the discounted base, everything in ATT.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: int, discount: int, tax_total: int, grand_total: int}
     */
    public function totals(SuiteWorkspace $workspace, array $items, int $discount = 0): array
    {
        $subtotal = 0;

        foreach ($items as $item) {
            $subtotal += $this->lineTotal($item);
        }

        $discount = max(0, min($discount, $subtotal));
        $netBase = $subtotal - $discount;

        $taxTotal = 0;

        if ($subtotal > 0) {
            foreach ($items as $item) {
                $taxRate = $this->taxRate($workspace, (int) ($item['tax_rate_id'] ?? 0));

                if ($taxRate === null) {
                    continue;
                }

                $share = intdiv($this->lineTotal($item) * $netBase, max(1, $subtotal));
                $taxTotal += $taxRate->taxOn($share);
            }
        }

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax_total' => $taxTotal,
            'grand_total' => $netBase + $taxTotal,
        ];
    }

    /**
     * The journal a document creates when it is issued.
     */
    private function postJournal(SuiteWorkspace $workspace, Document $document, ?int $userId): ?Journal
    {
        if (! $document->touchesLedger()) {
            return null;
        }

        $chart = $this->chart->ensure($workspace);
        $reverses = $document->isReversal();
        $net = (int) $document->subtotal - (int) $document->discount;
        $gross = (int) $document->grand_total;
        $tax = (int) $document->tax_total;

        // A note is the same story told backwards: the accounts it touches are
        // the accounts the document it reverses touched, with the sides swapped.
        $side = static fn (int $debit, int $credit): array => $reverses
            ? ['debit' => $credit, 'credit' => $debit]
            : ['debit' => $debit, 'credit' => $credit];

        $lines = [];

        if ($document->isExpense()) {
            // Money that has already gone. There is no payable to open because
            // nothing is owed to anybody: the expense debits its categories and
            // credits the account the money left, in one movement.
            foreach ($this->groupByAccount($document, 'expense', $chart[ChartOfAccounts::OTHER_EXPENSE], $net) as $accountId => $share) {
                $lines[] = [
                    'account' => $accountId,
                    ...$side($share, 0),
                    'memo' => $document->number,
                    'party' => $document->party,
                ];
            }

            if ($tax > 0) {
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    ...$side($tax, 0),
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => (int) $document->paid_account_id,
                ...$side(0, $gross),
                'memo' => $document->party?->name ?? 'Expense paid',
                'party' => $document->party,
            ];
        } elseif ($document->isRetainer()) {
            // Money taken for work not yet done is not income; it is something
            // held for the customer, so it lands in advances and stays there
            // until the invoice the retainer pays for is raised.
            $lines[] = [
                'account' => $chart[ChartOfAccounts::ADVANCES],
                ...$side(0, $net),
                'memo' => 'Held for '.($document->party?->name ?? 'the customer'),
                'party' => $document->party,
            ];

            if ($tax > 0) {
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    ...$side(0, $tax),
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => $chart[ChartOfAccounts::RECEIVABLE],
                ...$side($gross, 0),
                'memo' => $document->party?->name ?? 'Customer',
                'party' => $document->party,
            ];
        } elseif ($document->isSalesSide()) {
            // Sales: the customer owes the gross, revenue banks the net, tax waits in a liability.
            // A line whose item names its own income account earns there instead of
            // in the general Sales Revenue, which is what makes a service and a
            // piece of stock read as two different lines of the profit and loss.
            foreach ($this->groupByAccount($document, 'income', $chart[ChartOfAccounts::REVENUE], $net) as $accountId => $share) {
                $lines[] = [
                    // A credit note against sales is shown as returns rather than
                    // as negative revenue, so a report of the income account does
                    // not quietly understate what was actually sold.
                    'account' => $reverses ? $chart[ChartOfAccounts::RETURNS] : $accountId,
                    ...$side(0, $share),
                    'memo' => $document->number,
                    'party' => $document->party,
                ];
            }

            if ($tax > 0) {
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    ...$side(0, $tax),
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => $chart[ChartOfAccounts::RECEIVABLE],
                ...$side($gross, 0),
                'memo' => $document->party?->name ?? 'Customer',
                'party' => $document->party,
            ];
        } else {
            // Purchases: each line lands in its own expense account; tax-inclusive
            // expenses keep small books readable, and the payable is the gross.
            foreach ($this->groupByAccount($document, 'expense', $chart[ChartOfAccounts::COGS], $net) as $accountId => $share) {
                $lines[] = [
                    'account' => $accountId,
                    ...$side($share, 0),
                    'memo' => $document->number,
                    'party' => $document->party,
                ];
            }

            if ($tax > 0) {
                // Input tax is booked against the same liability the sales side
                // feeds, so a taxed bill balances the way a taxed invoice does.
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    ...$side($tax, 0),
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => $chart[ChartOfAccounts::PAYABLE],
                ...$side(0, $gross),
                'memo' => $document->party?->name ?? 'Vendor',
                'party' => $document->party,
            ];
        }

        $journal = $this->journals->post($workspace, [
            'posted_on' => $document->issue_date,
            'reference' => $document->number,
            'memo' => $this->label($document).' '.$document->number,
            'source' => $this->sourceFor($document),
            'source_key' => (string) $document->id,
            'created_by' => $userId,
        ], $lines);

        return $journal;
    }

    /**
     * The lines of a document, folded onto the account each one earns into or
     * spends on, with the discount taken off in proportion. Any cent the
     * proportions round away is settled on the largest account rather than into a
     * rounding account of its own, so the group always adds back to the net and
     * the journal balances to the ATT.
     *
     * @return array<int, int>
     */
    private function groupByAccount(Document $document, string $side, int $fallback, int $net): array
    {
        $column = $side === 'income' ? 'income_account_id' : 'expense_account_id';
        $byAccount = [];

        foreach ($document->items as $item) {
            $accountId = (int) ($item->{$column} ?? $fallback);
            $byAccount[$accountId] = ($byAccount[$accountId] ?? 0) + (int) $item->line_total;
        }

        $subtotal = max(1, (int) $document->subtotal);
        $shares = [];
        $posted = 0;

        foreach ($byAccount as $accountId => $amount) {
            $share = (int) floor($amount * $net / $subtotal);
            $posted += $share;
            $shares[$accountId] = $share;
        }

        $residual = $net - $posted;

        if ($residual !== 0 && $byAccount !== []) {
            $largest = array_keys($byAccount, max($byAccount), true)[0];
            $shares[$largest] = ($shares[$largest] ?? 0) + $residual;
        }

        return array_filter($shares, static fn (int $share): bool => $share !== 0);
    }

    private function label(Document $document): string
    {
        return match ($document->kind) {
            Document::KIND_CREDIT_NOTE => 'Credit note',
            Document::KIND_DEBIT_NOTE => 'Debit note',
            Document::KIND_EXPENSE => 'Expense',
            Document::KIND_RETAINER => 'Retainer',
            Document::KIND_BILL => 'Bill',
            default => 'Invoice',
        };
    }

    private function sourceFor(Document $document): string
    {
        return match ($document->kind) {
            Document::KIND_CREDIT_NOTE => Journal::SOURCE_CREDIT_NOTE,
            Document::KIND_DEBIT_NOTE => Journal::SOURCE_DEBIT_NOTE,
            Document::KIND_EXPENSE => Journal::SOURCE_EXPENSE,
            Document::KIND_BILL => Journal::SOURCE_BILL,
            default => Journal::SOURCE_INVOICE,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function replaceItems(SuiteWorkspace $workspace, Document $document, array $items): void
    {
        $document->items()->delete();

        $line = 0;

        foreach ($items as $item) {
            $line++;
            $taxRate = $this->taxRate($workspace, (int) ($item['tax_rate_id'] ?? 0));

            if (($item['unit_price'] ?? null) === null && ($item['accounting_item_id'] ?? null) === null) {
                throw ValidationException::withMessages([
                    'items' => ['Line '.$line.' needs a price, or an item that already has one.'],
                ]);
            }

            $lineTotal = $this->lineTotal($item);

            DocumentItem::query()->create([
                'document_id' => $document->id,
                'item_id' => $item['item_id'] ?? null,
                'accounting_item_id' => (int) ($item['accounting_item_id'] ?? 0) ?: null,
                'line_no' => $line,
                'description' => $this->required($item['description'] ?? null, 'description', 255),
                'unit' => $this->text($item['unit'] ?? null, 40),
                'quantity' => $this->quantity($item['quantity'] ?? 1),
                'unit_price' => max(0, (int) ($item['unit_price'] ?? 0)),
                'tax_rate_id' => $taxRate?->id,
                'expense_account_id' => $this->lineAccount($workspace, $item['expense_account_id'] ?? null, Account::TYPE_EXPENSE, 'expense'),
                'income_account_id' => $this->lineAccount($workspace, $item['income_account_id'] ?? null, Account::TYPE_INCOME, 'income'),
                'tax_amount' => $taxRate === null ? 0 : $taxRate->taxOn($lineTotal),
                'line_total' => $lineTotal,
            ]);
        }
    }

    /**
     * A line's own account, checked against the workspace's chart and against the
     * side of the profit and loss it belongs to. A revenue line pointed at an
     * expense account balances the journal and still lies on the report, so the
     * type is verified here rather than left to the posting.
     */
    private function lineAccount(SuiteWorkspace $workspace, mixed $id, string $type, string $noun): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $account = Account::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($account === null || $account->is_archived) {
            throw ValidationException::withMessages([
                'items' => ['Choose a '.$noun.' account from your own chart of accounts.'],
            ]);
        }

        if ($account->type !== $type) {
            throw ValidationException::withMessages([
                'items' => [$account->name.' is a '.$account->type.' account; a line needs a '.$noun.' one.'],
            ]);
        }

        return (int) $account->id;
    }

    /**
     * A bill line must say where the cost belongs, and only in this workspace's
     * own chart: a forged account id would otherwise wait until issue time to fail.
     */
    private function expenseAccount(SuiteWorkspace $workspace, mixed $id): ?int
    {
        return $this->lineAccount($workspace, $id, Account::TYPE_EXPENSE, 'expense');
    }

    /**
     * Fill a line from the workspace's own item catalogue.
     *
     * Only what the caller left out is taken from the item: a merchant who typed
     * a price on the line meant that price, and the catalogue must not quietly
     * rewrite an invoice. What is taken is the boring half — the name, the unit,
     * the tax rate and the account the money belongs to.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function applyCatalogue(SuiteWorkspace $workspace, array $items, string $direction): array
    {
        $wanted = [];

        foreach ($items as $item) {
            $id = (int) ($item['accounting_item_id'] ?? 0);

            if ($id > 0) {
                $wanted[] = $id;
            }
        }

        if ($wanted === []) {
            return $items;
        }

        $catalogue = Item::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', array_unique($wanted))
            ->get()
            ->keyBy('id');

        return array_map(function (array $item) use ($catalogue, $direction): array {
            $id = (int) ($item['accounting_item_id'] ?? 0);

            if ($id <= 0) {
                return $item;
            }

            $row = $catalogue->get($id);

            if ($row === null) {
                throw ValidationException::withMessages(['items' => ['No such item in this workspace.']]);
            }

            if (! $row->is_active) {
                throw ValidationException::withMessages([
                    'items' => [$row->name.' is retired from the catalogue. Re-activate it or write the line out in full.'],
                ]);
            }

            $allowed = $direction === Document::DIRECTION_OUT ? $row->buysFrom() : $row->sellsTo();

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'items' => [$row->name.' is a '.$row->kind.' item and cannot sit on this document.'],
                ]);
            }

            $account = $row->accountIdFor($direction);

            return array_merge($item, [
                'item_id' => $item['item_id'] ?? $row->item_id,
                'description' => $this->filled($item['description'] ?? null) ?? $row->name,
                'unit' => $this->filled($item['unit'] ?? null) ?? $row->unit,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => array_key_exists('unit_price', $item) && $item['unit_price'] !== null
                    ? (int) $item['unit_price']
                    : $row->priceFor($direction),
                'tax_rate_id' => array_key_exists('tax_rate_id', $item) && $item['tax_rate_id'] !== null
                    ? $item['tax_rate_id']
                    : $row->tax_rate_id,
                'expense_account_id' => $direction === Document::DIRECTION_OUT && $account !== null
                    ? ($item['expense_account_id'] ?? $account)
                    : ($item['expense_account_id'] ?? null),
                'income_account_id' => $direction === Document::DIRECTION_IN && $account !== null
                    ? ($item['income_account_id'] ?? $account)
                    : ($item['income_account_id'] ?? null),
            ]);
        }, $items);
    }

    /**
     * The drawer or current account an expense is paid out of. It has to be an
     * asset: pointing money-out at a liability would credit something that is not
     * money and leave the trial balance agreeing with a fiction.
     */
    private function priceListId(SuiteWorkspace $workspace, mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        $priceList = PriceList::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $id)
            ->active()
            ->first();

        if ($priceList === null) {
            throw ValidationException::withMessages(['price_list_id' => ['Choose an active price list in this workspace.']]);
        }

        return (int) $priceList->id;
    }

    private function paidAccount(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $account = Account::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($account === null || $account->is_archived || $account->type !== Account::TYPE_ASSET) {
            throw ValidationException::withMessages([
                'paid_account_id' => ['Choose the cash or bank account the money left.'],
            ]);
        }

        return (int) $account->id;
    }

    private function filled(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function lineTotal(array $item): int
    {
        $quantity = (float) $this->quantity($item['quantity'] ?? 1);
        $price = max(0, (int) ($item['unit_price'] ?? 0));

        return (int) floor($quantity * $price);
    }

    private function quantity(mixed $value): float
    {
        $quantity = (float) $value;

        if ($quantity <= 0) {
            throw ValidationException::withMessages(['items' => ['A line quantity must be greater than zero.']]);
        }

        return round($quantity, 3);
    }

    private function taxRate(SuiteWorkspace $workspace, int $id): ?TaxRate
    {
        if ($id <= 0) {
            return null;
        }

        $rate = TaxRate::query()
            ->where('workspace_id', $workspace->id)
            ->find($id);

        if ($rate === null) {
            throw ValidationException::withMessages(['items' => ['Unknown tax rate.']]);
        }

        return $rate;
    }

    private function resolveParty(SuiteWorkspace $workspace, mixed $partyId, string $kind): ?Party
    {
        $partyId = (int) $partyId;

        // A taxi ride or a power bill has no supplier worth keeping as a
        // contact, and the expense still posts: the account it was paid out of
        // is the only party the ledger needs.
        if ($partyId <= 0 && $kind === Document::KIND_EXPENSE) {
            return null;
        }

        if ($partyId <= 0) {
            throw ValidationException::withMessages(['party_id' => ['Choose the customer or vendor this document belongs to.']]);
        }

        $party = Party::query()->where('workspace_id', $workspace->id)->whereKey($partyId)->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        $needs = match ($kind) {
            Document::KIND_ESTIMATE, Document::KIND_INVOICE, Document::KIND_RETAINER => Party::KIND_CUSTOMER,
            Document::KIND_BILL, Document::KIND_EXPENSE => Party::KIND_VENDOR,
            // A note reverses whichever side it was raised against, so either
            // kind of contact is right; the direction reads off the party.
            default => null,
        };

        if ($needs !== null && ! $party->trades($needs)) {
            throw ValidationException::withMessages([
                'party_id' => [Str::title($needs).' needed: '.$party->name.' is only a '.$party->kind.'.'],
            ]);
        }

        return $party;
    }

    private function directionFor(string $kind, ?Party $party): string
    {
        if (in_array($kind, [Document::KIND_ESTIMATE, Document::KIND_INVOICE, Document::KIND_RETAINER], true)) {
            return Document::DIRECTION_IN;
        }

        if (in_array($kind, [Document::KIND_BILL, Document::KIND_EXPENSE, Document::KIND_ORDER], true)) {
            return Document::DIRECTION_OUT;
        }

        return $party?->trades(Party::KIND_CUSTOMER) ? Document::DIRECTION_IN : Document::DIRECTION_OUT;
    }

    private function assertDraft(Document $document, string $action): void
    {
        if ($document->status !== Document::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'document' => ['An issued document cannot be '.$action.'d. Issue a credit note instead.'],
            ]);
        }
    }

    /**
     * The next number for this kind, drawn from the workspace's own counter.
     *
     * Reading it off the counter instead of off the stored rows is what keeps two
     * sellers who issue on the same click from being handed the same invoice
     * number, and it means a voided document's number is never handed out again.
     */
    private function nextNumber(SuiteWorkspace $workspace, string $kind): string
    {
        $prefix = self::PREFIXES[$kind].'-';

        $next = $this->sequences->allocate(
            $workspace,
            'accounting.documents.'.$kind,
            fn (): int => $this->highestStored($workspace, $kind, $prefix),
        );

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * The highest number already stored the old way, so a workspace that has been
     * invoicing before this counter existed carries on from its own history.
     * Runs once per series, never on an ordinary issue.
     */
    private function highestStored(SuiteWorkspace $workspace, string $kind, string $prefix): int
    {
        return Document::query()
            ->where('workspace_id', $workspace->id)
            ->where('kind', $kind)
            ->where('number', 'like', $prefix.'%')
            ->pluck('number')
            ->reduce(static fn (int $carry, string $number): int => max($carry, (int) Str::after($number, '-')), 0);
    }

    private function dueDate(array $attributes, ?Party $party): ?Carbon
    {
        if (array_key_exists('due_date', $attributes)) {
            return $this->dateOrNull($attributes['due_date']);
        }

        if ($party === null || $party->terms_days <= 0) {
            return null;
        }

        return $this->date($attributes['issue_date'] ?? now())->copy()->addDays((int) $party->terms_days);
    }

    private function date(mixed $value): Carbon
    {
        return $value instanceof Carbon
            ? $value->copy()->startOfDay()
            : Carbon::parse((string) $value)->startOfDay();
    }

    private function dateOrNull(mixed $value): ?Carbon
    {
        return $value === null || $value === '' ? null : $this->date($value);
    }

    private function required(mixed $value, string $field, int $max): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            throw ValidationException::withMessages([$field => ['Each line needs a description.']]);
        }

        return mb_substr($value, 0, $max);
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
