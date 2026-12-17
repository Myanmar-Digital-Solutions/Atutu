<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of goods onto or off a shelf.
 *
 * The quantity is signed rather than paired with a direction column, so the
 * stock on hand is the sum of the rows and nothing has to be trusted to a
 * "current" number that someone could overwrite. A movement is written by
 * whatever actually happened — a document issued, goods received against an
 * order, an counted correction — and never by editing the total.
 */
class StockMove extends Model
{
    public const SOURCE_OPENING = 'opening';

    public const SOURCE_RECEIPT = 'receipt';

    public const SOURCE_PURCHASE = 'purchase';

    public const SOURCE_SALE = 'sale';

    public const SOURCE_RETURN = 'return';

    public const SOURCE_ADJUST = 'adjust';

    public const SOURCES = [
        self::SOURCE_OPENING,
        self::SOURCE_RECEIPT,
        self::SOURCE_PURCHASE,
        self::SOURCE_SALE,
        self::SOURCE_RETURN,
        self::SOURCE_ADJUST,
    ];

    public const SOURCE_LABELS = [
        self::SOURCE_OPENING => 'Opening stock',
        self::SOURCE_RECEIPT => 'Received against a purchase order',
        self::SOURCE_PURCHASE => 'Bought',
        self::SOURCE_SALE => 'Sold',
        self::SOURCE_RETURN => 'Returned',
        self::SOURCE_ADJUST => 'Counted in or out',
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_stock_moves';

    protected $fillable = [
        'workspace_id',
        'accounting_item_id',
        'document_id',
        'quantity',
        'source',
        'occurred_on',
        'reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'occurred_on' => 'date',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'accounting_item_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function isInbound(): bool
    {
        return (float) $this->quantity > 0;
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? $this->source;
    }

    /**
     * Movements up to and including a day: the shelf as it stood then, which is
     * what a report about a past week has to answer with.
     */
    public function scopeUpTo(Builder $query, ?\DateTimeInterface $to): Builder
    {
        return $to === null
            ? $query
            : $query->whereDate('occurred_on', '<=', $to->format('Y-m-d'));
    }
}
