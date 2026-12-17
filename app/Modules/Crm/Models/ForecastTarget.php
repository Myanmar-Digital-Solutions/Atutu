<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One month's ambition, for the whole workspace or for one seat in it.
 *
 * A target is a number and a month, and nothing else: what the pipeline is worth
 * against it is worked out when somebody asks, from the deals as they stand that
 * day. A forecast that stored its own answer would be a forecast that quietly
 * went stale the first time a deal moved.
 */
class ForecastTarget extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_forecast_targets';

    protected $fillable = [
        'workspace_id',
        'member_id',
        'period',
        'amount',
        'currency',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'amount' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'member_id');
    }

    /**
     * Whether this target counts for a seat, or for everybody.
     */
    public function isForEveryone(): bool
    {
        return $this->member_id === null;
    }
}
