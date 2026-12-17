<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the rate card: what a kyattha of gold at one fineness is worth on
 * one date, at one counter.
 *
 * A price is always two prices — what the shop pays and what it asks — so the
 * kind is part of the line, not a filter bolted onto it. A branch with no rate of
 * its own stands on the workspace line, which is how a shop that quotes one price
 * everywhere keeps one card and a shop that does not, keeps several.
 */
class Rate extends Model
{
    public const KIND_BUY = 'buy';

    public const KIND_SELL = 'sell';

    public const KINDS = [self::KIND_BUY, self::KIND_SELL];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_rates';

    protected $fillable = [
        'workspace_id',
        'branch_id',
        'kind',
        'fineness',
        'price_per_kyattha',
        'making_charge_per_kyattha',
        'wastage_bps',
        'effective_on',
        'note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'created_by');
    }

    public function isBuy(): bool
    {
        return $this->kind === self::KIND_BUY;
    }

    public function scopeKind(Builder $query, string $kind): Builder
    {
        return $query->where('kind', $kind);
    }
}
