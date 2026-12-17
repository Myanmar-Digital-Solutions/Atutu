<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * An estimate, an invoice, a bill or a credit note.
 *
 * Money owed (an unpaid invoice) has no ledger entry of its own until it is
 * issued: issuing posts the receivable or payable, payment settles it.
 */
class Document extends Model
{
    public const KIND_ESTIMATE = 'estimate';

    public const KIND_INVOICE = 'invoice';

    public const KIND_BILL = 'bill';

    public const KIND_CREDIT_NOTE = 'credit_note';

    /**
     * A purchase order is the only document kind that never touches the ledger:
     * it is a promise to a vendor, and the bill that follows it is the event.
     */
    public const KIND_ORDER = 'order';

    /**
     * Money out with no bill behind it. Unlike a bill it is not owed to anybody
     * once it is issued — the cash has already left — so it posts straight
     * against the account it was paid from and is settled the moment it is real.
     */
    public const KIND_EXPENSE = 'expense';

    /**
     * The purchase side of a credit note: something went back to the vendor and
     * the payable shrinks to match.
     */
    public const KIND_DEBIT_NOTE = 'debit_note';

    /**
     * Money taken before the work is done. Billed and collected like an invoice,
     * but until the work happens it is held for the customer rather than earned.
     */
    public const KIND_RETAINER = 'retainer';

    public const KINDS = [
        self::KIND_ESTIMATE,
        self::KIND_INVOICE,
        self::KIND_BILL,
        self::KIND_CREDIT_NOTE,
        self::KIND_ORDER,
        self::KIND_EXPENSE,
        self::KIND_DEBIT_NOTE,
        self::KIND_RETAINER,
    ];

    /**
     * The kinds that appear on the selling side of the desk.
     */
    public const SALES_KINDS = [
        self::KIND_ESTIMATE,
        self::KIND_INVOICE,
        self::KIND_CREDIT_NOTE,
        self::KIND_RETAINER,
    ];

    /**
     * The kinds that appear on the buying side.
     */
    public const PURCHASE_KINDS = [
        self::KIND_BILL,
        self::KIND_CREDIT_NOTE,
        self::KIND_DEBIT_NOTE,
        self::KIND_EXPENSE,
        self::KIND_ORDER,
    ];

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_SENT = 'sent';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_VOID = 'void';

    /**
     * Purchase order stages. They deliberately sit outside OPEN_STATUSES: a
     * merchant owes money on a bill, not on an order, so an order must never
     * appear in aged payables, in an unpaid count or as something a payment can
     * settle — only the bill it converts into does.
     */
    public const STATUS_ORDERED = 'ordered';

    public const STATUS_PARTIALLY_RECEIVED = 'partially_received';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_BILLED = 'billed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ORDER_STATUSES = [
        self::STATUS_ORDERED,
        self::STATUS_PARTIALLY_RECEIVED,
        self::STATUS_RECEIVED,
        self::STATUS_BILLED,
        self::STATUS_CANCELLED,
    ];

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ISSUED,
        self::STATUS_SENT,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_PARTIAL,
        self::STATUS_PAID,
        self::STATUS_OVERDUE,
        self::STATUS_VOID,
        self::STATUS_ORDERED,
        self::STATUS_PARTIALLY_RECEIVED,
        self::STATUS_RECEIVED,
        self::STATUS_BILLED,
        self::STATUS_CANCELLED,
    ];

    /**
     * The kinds that open a debt owed TO the workspace. A retainer belongs here
     * because the customer owes it like any other bill; what makes it different
     * is which account the money lands in once paid, not whether it is owed.
     */
    public const RECEIVABLE_KINDS = [
        self::KIND_INVOICE,
        self::KIND_RETAINER,
    ];

    /**
     * The kinds that open a debt the workspace owes to somebody else.
     */
    public const PAYABLE_KINDS = [
        self::KIND_BILL,
    ];

    /**
     * Statuses that still owe money, or may still owe money.
     */
    public const OPEN_STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_SENT,
        self::STATUS_PARTIAL,
        self::STATUS_OVERDUE,
    ];

    /**
     * The words a document is addressed with on paper and in mail. The desk
     * builds its own labels from the same kind, but a PDF and an email subject
     * line are written server-side and cannot ask the browser.
     *
     * @var array<string, string>
     */
    public const KIND_LABELS = [
        self::KIND_ESTIMATE => 'Estimate',
        self::KIND_INVOICE => 'Invoice',
        self::KIND_BILL => 'Bill',
        self::KIND_CREDIT_NOTE => 'Credit note',
        self::KIND_ORDER => 'Purchase order',
        self::KIND_EXPENSE => 'Expense',
        self::KIND_DEBIT_NOTE => 'Debit note',
        self::KIND_RETAINER => 'Retainer',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ISSUED => 'Issued',
        self::STATUS_SENT => 'Sent',
        self::STATUS_ACCEPTED => 'Accepted',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_PARTIAL => 'Part paid',
        self::STATUS_PAID => 'Paid',
        self::STATUS_OVERDUE => 'Overdue',
        self::STATUS_VOID => 'Void',
        self::STATUS_ORDERED => 'Ordered',
        self::STATUS_PARTIALLY_RECEIVED => 'Part received',
        self::STATUS_RECEIVED => 'Received',
        self::STATUS_BILLED => 'Billed',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_documents';

    protected $fillable = [
        'workspace_id',
        'kind',
        'direction',
        'number',
        'party_id',
        'paid_account_id',
        'template_id',
        'price_list_id',
        'status',
        'issue_date',
        'due_date',
        'reference',
        'currency',
        'subtotal',
        'discount',
        'tax_total',
        'grand_total',
        'amount_paid',
        'balance',
        'notes',
        'journal_id',
        'reverses_document_id',
        'expected_on',
        'converted_from_document_id',
        'converted_document_id',
        'converted_at',
        'created_by',
        'mailed_at',
        'reminded_at',
        'reminder_count',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'due_date' => 'date',
            'expected_on' => 'date',
            'converted_at' => 'datetime',
            'subtotal' => 'integer',
            'discount' => 'integer',
            'tax_total' => 'integer',
            'grand_total' => 'integer',
            'amount_paid' => 'integer',
            'balance' => 'integer',
            'mailed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'voided_at' => 'datetime',
            'reminder_count' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /**
     * The account an expense was paid out of — the credit side of its posting.
     */
    public function paidAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'paid_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DocumentItem::class, 'document_id')->orderBy('line_no');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'document_id');
    }

    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'accounting_payment_allocations', 'document_id', 'payment_id')
            ->withPivot('amount');
    }

    public function creditedBy(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_document_id');
    }

    public function reversed(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_document_id');
    }

    /**
     * The document this one was made from: a bill from an order, an invoice from
     * an estimate. Both directions are kept so the history reads either way.
     */
    public function convertedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'converted_from_document_id');
    }

    public function convertedTo(): HasMany
    {
        return $this->hasMany(self::class, 'converted_from_document_id');
    }

    /**
     * The wording this document was sent out in, when it was sent in one.
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    /**
     * Everything that happened to this document outside the ledger, oldest first:
     * the story a customer and a merchant can both read.
     */
    public function events(): HasMany
    {
        return $this->hasMany(DocumentEvent::class, 'document_id')->orderBy('id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isEstimate(): bool
    {
        return $this->kind === self::KIND_ESTIMATE;
    }

    public function isPurchaseOrder(): bool
    {
        return $this->kind === self::KIND_ORDER;
    }

    public function isCreditNote(): bool
    {
        return $this->kind === self::KIND_CREDIT_NOTE;
    }

    public function isDebitNote(): bool
    {
        return $this->kind === self::KIND_DEBIT_NOTE;
    }

    public function isExpense(): bool
    {
        return $this->kind === self::KIND_EXPENSE;
    }

    public function isRetainer(): bool
    {
        return $this->kind === self::KIND_RETAINER;
    }

    /**
     * Either note: a document whose whole purpose is to shrink what was already
     * owed. Both reverse a sibling, and both count against the balance of the
     * document they were raised from without any money moving.
     */
    public function isReversal(): bool
    {
        return $this->isCreditNote() || $this->isDebitNote();
    }

    /**
     * Invoices, estimates and retainers sit on the sales side; bills, expenses and
     * the notes that reverse them sit on the purchase side. A note follows
     * whichever side it was raised against, which is why it is read off the
     * direction rather than the kind.
     */
    public function isSalesSide(): bool
    {
        return in_array($this->kind, [self::KIND_ESTIMATE, self::KIND_INVOICE, self::KIND_RETAINER], true)
            || ($this->isReversal() && $this->direction === self::DIRECTION_IN);
    }

    /**
     * A document that is paid the moment it is issued, so it never joins the aged
     * lists and no payment can be recorded against it.
     */
    public function settlesOnIssue(): bool
    {
        return $this->isExpense();
    }

    /**
     * An estimate promises nothing to the ledger and a purchase order promises
     * something to a vendor; neither is a transaction.
     */
    public function touchesLedger(): bool
    {
        return ! in_array($this->kind, [self::KIND_ESTIMATE, self::KIND_ORDER], true);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * Only a document that carries a debt is paid against. A note is settled by
     * reducing the document it reverses, and an expense has already been paid.
     */
    public function isSettleable(): bool
    {
        return in_array($this->kind, [self::KIND_INVOICE, self::KIND_BILL, self::KIND_RETAINER], true) && $this->isOpen();
    }

    public function isOverdue(): bool
    {
        return $this->isOpen()
            && $this->due_date !== null
            && $this->due_date->lt(now()->startOfDay());
    }

    /**
     * Whether the schedule may chase this document today.
     *
     * The template decides the manners — how early the first note may come, how
     * long the next one waits, and when to stop — and nothing is chased that no
     * longer owes money. A document with no due date is never chased, because
     * there is no day to be late against.
     */
    public function reminderDue(?DocumentTemplate $template, DateTimeInterface $now): bool
    {
        if ($template === null || ! $this->isOpen() || $this->due_date === null || (int) $this->balance <= 0) {
            return false;
        }

        if ($this->reminder_count >= max(0, (int) $template->reminders_max)) {
            return false;
        }

        $today = Carbon::instance($now)->startOfDay();
        $due = $this->due_date->copy()->startOfDay();
        $last = $this->reminded_at === null ? null : $this->reminded_at->copy()->startOfDay();

        if ($last === null) {
            return $today->greaterThanOrEqualTo($due->copy()->subDays(max(0, (int) $template->remind_before)));
        }

        return $today->greaterThanOrEqualTo($last->addDays(max(1, (int) $template->remind_every)));
    }

    public function kindLabel(): string
    {
        return self::KIND_LABELS[(string) $this->kind] ?? Str::title(str_replace('_', ' ', (string) $this->kind));
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(string) $this->status] ?? Str::title(str_replace('_', ' ', (string) $this->status));
    }

    /**
     * A note reduces what is owed, so its signed effect on the balance of the
     * document it reverses is negative.
     */
    public function signedTotal(): int
    {
        return $this->isReversal() ? -(int) $this->grand_total : (int) $this->grand_total;
    }
}
