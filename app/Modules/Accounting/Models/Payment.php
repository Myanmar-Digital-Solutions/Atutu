<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money that actually moved: in from a customer, out to a vendor, or a refund.
 */
class Payment extends Model
{
    public const KIND_RECEIPT = 'receipt';

    public const KIND_DISBURSEMENT = 'disbursement';

    public const KIND_REFUND = 'refund';

    public const KIND_ADVANCE = 'advance';

    public const KINDS = [
        self::KIND_RECEIPT,
        self::KIND_DISBURSEMENT,
        self::KIND_REFUND,
        self::KIND_ADVANCE,
    ];

    public const METHODS = ['cash', 'bank', 'wallet', 'card'];

    public const STATUS_RECORDED = 'recorded';

    public const STATUS_VOID = 'void';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_payments';

    protected $fillable = [
        'workspace_id',
        'kind',
        'status',
        'party_id',
        'number',
        'amount',
        'paid_on',
        'method',
        'reference',
        'notes',
        'account_id',
        'journal_id',
        'bank_transaction_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'amount' => 'integer',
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

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'accounting_payment_allocations', 'payment_id', 'document_id')
            ->withPivot('amount');
    }

    /**
     * Money leaving the workspace: a vendor payment or a customer refund.
     */
    public function isOutgoing(): bool
    {
        return in_array($this->kind, [self::KIND_DISBURSEMENT, self::KIND_REFUND], true);
    }
}
