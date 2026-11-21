<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Models\PaymentAllocation;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Services\SequenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    ];

    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccounts $chart,
        private readonly SequenceService $sequences,
        private readonly AutomationService $automations,
        private readonly CustomFieldService $customFields,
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

        $document = DB::transaction(function () use ($workspace, $actor, $attributes, $items, $kind, $party, $direction): Document {
            $totals = $this->totals($workspace, $items, (int) ($attributes['discount'] ?? 0));

            $document = Document::query()->create([
                'workspace_id' => $workspace->id,
                'kind' => $kind,
                'direction' => $direction,
                'number' => $this->nextNumber($workspace, $kind),
                'party_id' => $party?->id,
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

        DB::transaction(function () use ($workspace, $document, $attributes, $items): void {
            $party = array_key_exists('party_id', $attributes)
                ? $this->resolveParty($workspace, $attributes['party_id'], $document->kind)
                : $document->party;

            $lines = $items ?? $document->items->map(static fn (DocumentItem $item): array => [
                'item_id' => $item->item_id,
                'description' => $item->description,
                'unit' => $item->unit,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'tax_rate_id' => $item->tax_rate_id,
                'expense_account_id' => $item->expense_account_id,
            ])->all();

            $document->fill([
                'party_id' => $party?->id,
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

        if ((int) $document->grand_total <= 0 && ! $document->isCreditNote()) {
            throw ValidationException::withMessages(['items' => ['A document with no value cannot be issued.']]);
        }

        $journal = $this->postJournal($workspace, $document, $userId);

        $document->forceFill([
            'status' => $document->isEstimate() ? Document::STATUS_SENT : Document::STATUS_ISSUED,
            'journal_id' => $journal?->id,
            'balance' => $journal === null ? 0 : (int) $document->grand_total,
            'mailed_at' => $document->isEstimate() ? now() : $document->mailed_at,
        ])->save();

        return $document->fresh()->load('journal.lines');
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

        DB::transaction(function () use ($workspace, $document, $userId): void {
            if ($document->journal_id !== null) {
                $journal = Journal::query()->find($document->journal_id);

                if ($journal !== null && $journal->status !== Journal::STATUS_VOID) {
                    $this->journals->void($workspace, $journal, $userId, 'Voided '.$document->number);
                }
            }

            $document->forceFill(['status' => Document::STATUS_VOID, 'voided_at' => now(), 'balance' => 0])->save();
        });

        return $document->fresh();
    }

    /**
     * Issue a credit note against a document, reducing what is owed.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $items
     */
    public function creditNote(
        SuiteWorkspace $workspace,
        Document $original,
        ?SuiteMember $actor,
        array $attributes = [],
        ?array $items = null,
    ): Document {
        if (! in_array($original->kind, [Document::KIND_INVOICE, Document::KIND_BILL], true)) {
            throw ValidationException::withMessages(['document' => ['Credit notes are raised against an invoice or a bill.']]);
        }

        if (! $original->isOpen() && $original->status !== Document::STATUS_PAID) {
            throw ValidationException::withMessages(['document' => ['That document is not open for a credit note.']]);
        }

        $lines = $items ?? [['description' => 'Credit for '.$original->number, 'quantity' => 1, 'unit_price' => (int) $original->balance]];

        $note = $this->create($workspace, $actor, [
            'kind' => Document::KIND_CREDIT_NOTE,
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
        ], $estimate->items->map(static fn (DocumentItem $item): array => [
            'item_id' => $item->item_id,
            'description' => $item->description,
            'unit' => $item->unit,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
            'tax_rate_id' => $item->tax_rate_id,
            'expense_account_id' => $item->expense_account_id,
        ])->all());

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

        // A credit note reduces what is owed without any money moving, so it is
        // counted beside the payments rather than as one.
        $credited = (int) Document::query()
            ->where('reverses_document_id', $document->id)
            ->where('kind', Document::KIND_CREDIT_NOTE)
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

        $document->forceFill([
            'amount_paid' => $paid,
            'balance' => $balance,
            'status' => $status,
        ])->save();

        return $document->fresh();
    }

    /**
     * Sweep the open documents whose due date has passed.
     */
    public function markOverdue(SuiteWorkspace $workspace): int
    {
        $due = Document::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', [Document::KIND_INVOICE, Document::KIND_BILL])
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
        if ($document->isEstimate()) {
            return null;
        }

        $chart = $this->chart->ensure($workspace);
        $lines = [];

        if ($document->isSalesSide()) {
            // Sales: the customer owes the gross, revenue banks the net, tax waits in a liability.
            $lines[] = [
                'account' => $document->isCreditNote() ? $chart[ChartOfAccounts::RETURNS] : $chart[ChartOfAccounts::REVENUE],
                'debit' => $document->isCreditNote() ? (int) $document->subtotal - (int) $document->discount : 0,
                'credit' => $document->isCreditNote() ? 0 : (int) $document->subtotal - (int) $document->discount,
                'memo' => $document->number,
                'party' => $document->party,
            ];

            if ((int) $document->tax_total > 0) {
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    'debit' => $document->isCreditNote() ? (int) $document->tax_total : 0,
                    'credit' => $document->isCreditNote() ? 0 : (int) $document->tax_total,
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => $chart[ChartOfAccounts::RECEIVABLE],
                'debit' => $document->isCreditNote() ? 0 : (int) $document->grand_total,
                'credit' => $document->isCreditNote() ? (int) $document->grand_total : 0,
                'memo' => $document->party?->name ?? 'Customer',
                'party' => $document->party,
            ];
        } else {
            // Purchases: each line lands in its own expense account; tax-inclusive
            // expenses keep small books readable, and the payable is the gross.
            $byAccount = [];

            foreach ($document->items as $item) {
                $accountId = (int) ($item->expense_account_id ?? $chart[ChartOfAccounts::COGS]);
                $byAccount[$accountId] = ($byAccount[$accountId] ?? 0) + (int) $item->line_total;
            }

            $net = (int) $document->subtotal - (int) $document->discount;
            $posted = 0;

            foreach ($byAccount as $accountId => $amount) {
                $share = $net > 0 ? (int) floor($amount * $net / max(1, (int) $document->subtotal)) : $amount;
                $posted += $share;
                $lines[] = [
                    'account' => $accountId,
                    'debit' => $document->isCreditNote() ? 0 : $share,
                    'credit' => $document->isCreditNote() ? $share : 0,
                    'memo' => $document->number,
                    'party' => $document->party,
                ];
            }

            $residual = $net - $posted;

            if ($residual !== 0) {
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::OTHER_EXPENSE],
                    'debit' => $document->isCreditNote() ? 0 : abs($residual),
                    'credit' => $document->isCreditNote() ? abs($residual) : 0,
                    'memo' => 'Discount rounding on '.$document->number,
                ];
            }

            if ((int) $document->tax_total > 0) {
                // Input tax is booked against the same liability the sales side
                // feeds, so a taxed bill balances the way a taxed invoice does.
                $lines[] = [
                    'account' => $chart[ChartOfAccounts::TAX_PAYABLE],
                    'debit' => $document->isCreditNote() ? 0 : (int) $document->tax_total,
                    'credit' => $document->isCreditNote() ? (int) $document->tax_total : 0,
                    'memo' => 'Tax on '.$document->number,
                ];
            }

            $lines[] = [
                'account' => $chart[ChartOfAccounts::PAYABLE],
                'debit' => $document->isCreditNote() ? (int) $document->grand_total : 0,
                'credit' => $document->isCreditNote() ? 0 : (int) $document->grand_total,
                'memo' => $document->party?->name ?? 'Vendor',
                'party' => $document->party,
            ];
        }

        $journal = $this->journals->post($workspace, [
            'posted_on' => $document->issue_date,
            'reference' => $document->number,
            'memo' => ($document->isCreditNote() ? 'Credit note ' : 'Bill ').$document->number,
            'source' => $document->isCreditNote()
                ? Journal::SOURCE_CREDIT_NOTE
                : ($document->kind === Document::KIND_BILL ? Journal::SOURCE_BILL : Journal::SOURCE_INVOICE),
            'source_key' => (string) $document->id,
            'created_by' => $userId,
        ], $lines);

        return $journal;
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
            $lineTotal = $this->lineTotal($item);

            DocumentItem::query()->create([
                'document_id' => $document->id,
                'item_id' => $item['item_id'] ?? null,
                'line_no' => $line,
                'description' => $this->required($item['description'] ?? null, 'description', 255),
                'unit' => $this->text($item['unit'] ?? null, 40),
                'quantity' => $this->quantity($item['quantity'] ?? 1),
                'unit_price' => max(0, (int) ($item['unit_price'] ?? 0)),
                'tax_rate_id' => $taxRate?->id,
                'expense_account_id' => $this->expenseAccount($workspace, $item['expense_account_id'] ?? null),
                'tax_amount' => $taxRate === null ? 0 : $taxRate->taxOn($lineTotal),
                'line_total' => $lineTotal,
            ]);
        }
    }

    /**
     * A bill line must say where the cost belongs, and only in this workspace's
     * own chart: a forged account id would otherwise wait until issue time to fail.
     */
    private function expenseAccount(SuiteWorkspace $workspace, mixed $id): ?int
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
                'items' => ['Choose an expense account from your own chart of accounts.'],
            ]);
        }

        return (int) $account->id;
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

        if ($partyId <= 0) {
            throw ValidationException::withMessages(['party_id' => ['Choose the customer or vendor this document belongs to.']]);
        }

        $party = Party::query()->where('workspace_id', $workspace->id)->whereKey($partyId)->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        $needs = match ($kind) {
            Document::KIND_ESTIMATE, Document::KIND_INVOICE => Party::KIND_CUSTOMER,
            Document::KIND_BILL => Party::KIND_VENDOR,
            // A credit note reverses whichever side it was raised against, so either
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
        if (in_array($kind, [Document::KIND_ESTIMATE, Document::KIND_INVOICE], true)) {
            return Document::DIRECTION_IN;
        }

        if ($kind === Document::KIND_BILL) {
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
