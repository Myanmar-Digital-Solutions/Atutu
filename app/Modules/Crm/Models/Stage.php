<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One step of a pipeline, and how far along a deal standing there really is.
 *
 * `probability` is the merchant's own judgement of the odds, in whole percent:
 * the weighted value a funnel reports is amount times this, so a stage that says
 * 60 means six deals of the same size are expected to close as three.
 */
class Stage extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_stages';

    protected $fillable = [
        'pipeline_id',
        'name',
        'position',
        'probability',
        'is_won',
        'is_lost',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'probability' => 'integer',
            'is_won' => 'boolean',
            'is_lost' => 'boolean',
        ];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'stage_id');
    }

    /**
     * An exit stage ends a deal; nothing is worked once a deal reaches one.
     */
    public function isExit(): bool
    {
        return $this->is_won || $this->is_lost;
    }

    public function isWon(): bool
    {
        return (bool) $this->is_won;
    }

    public function isLost(): bool
    {
        return (bool) $this->is_lost;
    }
}
