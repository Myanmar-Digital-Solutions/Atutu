<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What happened at the counter: one dated event, weighed and priced, posted once.
 *
 * A buy takes gold in and money out; a sell does the opposite; an exchange does
 * both at once and the difference in money settles the gap between them. A melt
 * and a transfer move metal inside the shop without touching a customer, and an
 * adjustment is the shop admitting the shelf and the book disagreed.
 *
 * The money figures are all stored, not derived on read: they are the figures the
 * merchant confirmed at the counter, and the journal that gets posted must say the
 * same thing even if a rate is restated tomorrow.
 */
class GoldTicket extends Model
{
    public const KIND_BUY = 'buy';

    public const KIND_SELL = 'sell';

    public const KIND_EXCHANGE = 'exchange';

    public const KIND_MELT = 'melt';

    public const KIND_TRANSFER = 'transfer';

    public const KIND_ADJUST = 'adjust';

    public const KINDS = [
        self::KIND_BUY,
        self::KIND_SELL,
        self::KIND_EXCHANGE,
        self::KIND_MELT,
        self::KIND_TRANSFER,
        self::KIND_ADJUST,
    ];

    /** The kinds that stand between the shop and a customer. */
    public const TRADING_KINDS = [self::KIND_BUY, self::KIND_SELL, self::KIND_EXCHANGE];

    public const STATUS_POSTED = 'posted';

    public const STATUS_VOID = 'void';

    public const STATUSES = [self::STATUS_POSTED, self::STATUS_VOID];

    /** 'credit' is the counter letting a trusted customer settle later, in either direction. */
    public const PAYMENT_METHODS = ['cash', 'bank', 'wallet', 'card', 'credit'];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_tickets';

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'target_branch_id',
        'number',
        'kind',
        'status',
        'party_id',
        'occurred_on',
        'currency',
        'gross_weight_ug',
        'fine_weight_ug',
        'wastage_ug',
        'stock_in_value',
        'stock_out_cost',
        'sell_value',
        'making_charge',
        'discount',
        'money_in',
        'money_out',
        'payment_method',
        'payment_reference',
        'jeweler',
        'journal_id',
        'note',
        'created_by',
        'voided_at',
        'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function targetBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'target_branch_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoldTicketLine::class, 'ticket_id')->orderBy('position');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'ticket_id');
    }

    public function scopePosted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_POSTED);
    }

    public function scopeKind(Builder $query, string $kind): Builder
    {
        return $query->where('kind', $kind);
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isVoid(): bool
    {
        return $this->status === self::STATUS_VOID;
    }

    /**
     * What the customer handed over minus what the shop gave them: the cash
     * drawer's figure, kept next to the ledger's so the two can be compared.
     */
    public function netMoney(): int
    {
        return (int) $this->money_in - (int) $this->money_out;
    }
}
