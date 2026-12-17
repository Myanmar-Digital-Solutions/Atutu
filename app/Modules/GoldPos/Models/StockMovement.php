<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A weight that moved, and why.
 *
 * Stock is the sum of these rows, not a column somebody maintains: a shelf that
 * only answers when the last ticket was written is a shelf that cannot explain
 * itself a month later. So the weight is signed — gold in is positive, gold out
 * is negative — and every row carries the fineness it moved at.
 *
 * Pawn rows are custody, not stock: the shop holds the metal but may not sell it,
 * so they are counted apart and only join the shelf on forfeiture.
 */
class StockMovement extends Model
{
    public const KIND_BUY_IN = 'buy_in';

    public const KIND_SELL_OUT = 'sell_out';

    public const KIND_MELT_IN = 'melt_in';

    public const KIND_MELT_OUT = 'melt_out';

    public const KIND_EXCHANGE_IN = 'exchange_in';

    public const KIND_EXCHANGE_OUT = 'exchange_out';

    public const KIND_TRANSFER_IN = 'transfer_in';

    public const KIND_TRANSFER_OUT = 'transfer_out';

    public const KIND_ADJUST_IN = 'adjust_in';

    public const KIND_ADJUST_OUT = 'adjust_out';

    public const KIND_PAWN_IN = 'pawn_in';

    public const KIND_PAWN_OUT = 'pawn_out';

    public const KIND_FORFEIT_IN = 'forfeit_in';

    public const KINDS = [
        self::KIND_BUY_IN,
        self::KIND_SELL_OUT,
        self::KIND_MELT_IN,
        self::KIND_MELT_OUT,
        self::KIND_EXCHANGE_IN,
        self::KIND_EXCHANGE_OUT,
        self::KIND_TRANSFER_IN,
        self::KIND_TRANSFER_OUT,
        self::KIND_ADJUST_IN,
        self::KIND_ADJUST_OUT,
        self::KIND_PAWN_IN,
        self::KIND_PAWN_OUT,
        self::KIND_FORFEIT_IN,
    ];

    /** The movements that change what the shop owns and may sell. */
    public const STOCK_KINDS = [
        self::KIND_BUY_IN,
        self::KIND_SELL_OUT,
        self::KIND_MELT_IN,
        self::KIND_MELT_OUT,
        self::KIND_EXCHANGE_IN,
        self::KIND_EXCHANGE_OUT,
        self::KIND_TRANSFER_IN,
        self::KIND_TRANSFER_OUT,
        self::KIND_ADJUST_IN,
        self::KIND_ADJUST_OUT,
        self::KIND_FORFEIT_IN,
    ];

    /** The movements that only change who is holding the metal. */
    public const CUSTODY_KINDS = [self::KIND_PAWN_IN, self::KIND_PAWN_OUT];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_movements';

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'lot_id',
        'ticket_id',
        'pawn_id',
        'kind',
        'weight_ug',
        'fineness',
        'fine_weight_ug',
        'value',
        'occurred_on',
        'reason',
        'actor_member_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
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

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(GoldTicket::class, 'ticket_id');
    }

    public function pawn(): BelongsTo
    {
        return $this->belongsTo(Pawn::class, 'pawn_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'actor_member_id');
    }

    public function scopeStock(Builder $query): Builder
    {
        return $query->whereIn('kind', self::STOCK_KINDS);
    }

    public function scopeCustody(Builder $query): Builder
    {
        return $query->whereIn('kind', self::CUSTODY_KINDS);
    }

    public function scopeUntil(Builder $query, string $date): Builder
    {
        return $query->whereDate('occurred_on', '<=', $date);
    }

    /**
     * What a pile of these rows adds up to: gross, fine and value, kept apart so
     * a report never has to restate the maths a counter already did.
     *
     * @return array{weight_ug: int, fine_weight_ug: int, value: int}
     */
    public static function summarize(Builder $query): array
    {
        $row = $query->selectRaw('COALESCE(SUM(weight_ug), 0) AS weight_ug')
            ->selectRaw('COALESCE(SUM(fine_weight_ug), 0) AS fine_weight_ug')
            ->selectRaw('COALESCE(SUM(value), 0) AS value')
            ->first();

        return [
            'weight_ug' => (int) ($row->weight_ug ?? 0),
            'fine_weight_ug' => (int) ($row->fine_weight_ug ?? 0),
            'value' => (int) ($row->value ?? 0),
        ];
    }

    public function isStock(): bool
    {
        return in_array($this->kind, self::STOCK_KINDS, true);
    }

    public function isCustody(): bool
    {
        return in_array($this->kind, self::CUSTODY_KINDS, true);
    }
}
