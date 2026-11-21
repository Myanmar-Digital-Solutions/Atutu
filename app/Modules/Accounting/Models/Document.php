<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public const KINDS = [
        self::KIND_ESTIMATE,
        self::KIND_INVOICE,
        self::KIND_BILL,
        self::KIND_CREDIT_NOTE,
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
     * Statuses that still owe money, or may still owe money.
     */
    public const OPEN_STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_SENT,
        self::STATUS_PARTIAL,
        self::STATUS_OVERDUE,
    ];

    protected $table = 'accounting_documents';

    protected $fillable = [
        'workspace_id',
        'kind',
        'direction',
        'number',
        'party_id',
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
            'voided_at' => 'datetime',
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

    /**
     * Invoices and estimates sit on the sales side; bills and their credit notes
     * sit on the purchase side.
     */
    public function isSalesSide(): bool
    {
        return in_array($this->kind, [self::KIND_ESTIMATE, self::KIND_INVOICE], true)
            || ($this->isCreditNote() && $this->direction === self::DIRECTION_IN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * Only an invoice or a bill is paid against. A credit note is settled by
     * reducing the document it reverses, not by money moving.
     */
    public function isSettleable(): bool
    {
        return in_array($this->kind, [self::KIND_INVOICE, self::KIND_BILL], true) && $this->isOpen();
    }

    public function isOverdue(): bool
    {
        return $this->isOpen()
            && $this->due_date !== null
            && $this->due_date->lt(now()->startOfDay());
    }

    /**
     * A credit note reduces what is owed, so its signed effect on the balance of
     * the document it reverses is negative.
     */
    public function signedTotal(): int
    {
        return $this->isCreditNote() ? -(int) $this->grand_total : (int) $this->grand_total;
    }
}
