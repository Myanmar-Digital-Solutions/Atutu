<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Accounting\Models\Party;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One piece of gold standing in one branch.
 *
 * A lot is the shop's word for a physical thing: a chain, a bar, a bag of flakes
 * swept off the bench. Its weight and fineness are what the scale and the test
 * said when it came in, and both stay on the row, because a lot sold at a
 * different fineness than it was bought is a shop that argues with the market.
 *
 * A lot never changes hands by being edited. It changes by a movement, so the
 * shelf and the ledger can always be reconciled against each other.
 */
class Lot extends Model
{
    public const KIND_ORNAMENT = 'ornament';

    public const KIND_BAR = 'bar';

    public const KIND_RAW = 'raw';

    public const KIND_FLAKE = 'flake';

    public const KIND_SCRAP = 'scrap';

    public const KINDS = [
        self::KIND_ORNAMENT,
        self::KIND_BAR,
        self::KIND_RAW,
        self::KIND_FLAKE,
        self::KIND_SCRAP,
    ];

    public const STATUS_IN_STOCK = 'in_stock';

    public const STATUS_SOLD = 'sold';

    public const STATUS_MELTED = 'melted';

    public const STATUS_EXCHANGED = 'exchanged';

    public const STATUS_FROZEN = 'frozen';

    public const STATUSES = [
        self::STATUS_IN_STOCK,
        self::STATUS_SOLD,
        self::STATUS_MELTED,
        self::STATUS_EXCHANGED,
        self::STATUS_FROZEN,
    ];

    public const SOURCE_BUY = 'buy';

    public const SOURCE_MELT = 'melt';

    public const SOURCE_EXCHANGE = 'exchange';

    public const SOURCE_FORFEIT = 'forfeit';

    public const SOURCE_TRANSFER = 'transfer';

    public const SOURCE_OPENING = 'opening';

    public const SOURCE_ADJUST = 'adjust';

    public const SOURCES = [
        self::SOURCE_BUY,
        self::SOURCE_MELT,
        self::SOURCE_EXCHANGE,
        self::SOURCE_FORFEIT,
        self::SOURCE_TRANSFER,
        self::SOURCE_OPENING,
        self::SOURCE_ADJUST,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_lots';

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'number',
        'label',
        'kind',
        'item_id',
        'fineness',
        'weight_ug',
        'quantity',
        'cost',
        'making_charge',
        'status',
        'source',
        'party_id',
        'melted_from_lot_id',
        'note',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** The item master this kind of piece is filed under, when it is a stock line. */
    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function meltedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'melted_from_lot_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'lot_id');
    }

    public function ticketLines(): HasMany
    {
        return $this->hasMany(GoldTicketLine::class, 'lot_id');
    }

    public function pawns(): HasMany
    {
        return $this->hasMany(Pawn::class, 'lot_id');
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_IN_STOCK);
    }

    public function isInStock(): bool
    {
        return $this->status === self::STATUS_IN_STOCK;
    }

    /** The gold inside the piece, before anyone argues about what it is worth. */
    public function fineWeightUg(): int
    {
        return GoldUnits::fineWeight((int) $this->weight_ug, (int) $this->fineness);
    }
}
