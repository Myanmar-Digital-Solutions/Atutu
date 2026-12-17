<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A row from a bank statement or the wallet feed.
 *
 * It is evidence, not a posting: matching it to a document or payment is what
 * lets the ledger see it.
 */
class BankTransaction extends Model
{
    public const STATUS_UNCLEARED = 'uncleared';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_IGNORED = 'ignored';

    public const STATUSES = [self::STATUS_UNCLEARED, self::STATUS_MATCHED, self::STATUS_IGNORED];

    public const SOURCE_STATEMENT = 'statement';

    public const SOURCE_WALLET = 'wallet';

    public const SOURCE_MANUAL = 'manual';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_bank_transactions';

    protected $fillable = [
        'workspace_id',
        'bank_account_id',
        'occurred_on',
        'description',
        'reference',
        'amount',
        'source',
        'external_id',
        'status',
        'matched_document_id',
        'matched_party_id',
        'rule_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'amount' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function matchedDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'matched_document_id');
    }

    public function matchedParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'matched_party_id');
    }

    /**
     * The banking rule that decided this row, if a rule decided it at all.
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(BankRule::class, 'rule_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'bank_transaction_id');
    }

    public function scopeUnmatched(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_UNCLEARED);
    }

    public function isIncome(): bool
    {
        return (int) $this->amount > 0;
    }
}
