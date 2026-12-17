<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One counter of one shop: a place that weighs gold and pays money for it.
 *
 * A branch is where stock physically stands, so every lot, ticket and pawn hangs
 * off one. The head office is not a rank above the others — it is simply the
 * branch that holds the master rate card when a shop quotes one price for
 * everywhere and lets the branches differ from it.
 */
class Branch extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_branches';

    protected $fillable = [
        'workspace_id',
        'name',
        'code',
        'is_head_office',
        'address',
        'phone',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_head_office' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function rates(): HasMany
    {
        return $this->hasMany(Rate::class, 'branch_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(Lot::class, 'branch_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(GoldTicket::class, 'branch_id');
    }

    public function transfersIn(): HasMany
    {
        return $this->hasMany(GoldTicket::class, 'target_branch_id');
    }

    public function pawns(): HasMany
    {
        return $this->hasMany(Pawn::class, 'branch_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'branch_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
