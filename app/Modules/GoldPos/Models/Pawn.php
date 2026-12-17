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
 * A loan against somebody else's gold.
 *
 * The shop holds the metal, the customer holds the debt, and the terms are on the
 * row: what it was valued at, what was lent against that, the monthly rate and
 * the date it falls due. Repayments are summed, never stored in a running
 * balance, so a pawn book read twice says the same thing twice.
 *
 * An ornament on pawn is not stock — the shop cannot sell it and would not book
 * it as its own. It joins the shelf only when the borrower does not come back.
 */
class Pawn extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXTENDED = 'extended';

    public const STATUS_REDEEMED = 'redeemed';

    public const STATUS_FORFEITED = 'forfeited';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_EXTENDED,
        self::STATUS_REDEEMED,
        self::STATUS_FORFEITED,
    ];

    /** The statuses where the shop still holds the metal. */
    public const LIVE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_EXTENDED];

    /** A pawn is settled with money that actually moved, never on a tab. */
    public const PAYMENT_METHODS = ['cash', 'bank', 'wallet', 'card'];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_pawns';

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'lot_id',
        'number',
        'party_id',
        'description',
        'fineness',
        'weight_ug',
        'fine_weight_ug',
        'valuation',
        'principal',
        'interest_bps',
        'start_on',
        'due_on',
        'status',
        'principal_repaid',
        'interest_repaid',
        'extensions',
        'last_interest_on',
        'closed_at',
        'journal_id',
        'currency',
        'payment_method',
        'payment_reference',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_on' => 'date',
            'due_on' => 'date',
            'last_interest_on' => 'date',
            'closed_at' => 'datetime',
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

    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class, 'lot_id');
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

    public function payments(): HasMany
    {
        return $this->hasMany(PawnPayment::class, 'pawn_id')->orderByDesc('id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'pawn_id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function scopeDue(Builder $query, string $date): Builder
    {
        return $query->live()->whereDate('due_on', '<=', $date);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE_STATUSES, true);
    }

    public function isOverdue(): bool
    {
        return $this->isLive() && $this->due_on !== null && $this->due_on->isPast();
    }

    /**
     * The money still owed before any further interest runs. A closed loan owes
     * nothing: it was cleared by payment or written off by forfeiture, and the
     * figures left in the row are the history of how it got there.
     */
    public function principalOutstanding(): int
    {
        return $this->isLive() ? max(0, (int) $this->principal - (int) $this->principal_repaid) : 0;
    }
}
