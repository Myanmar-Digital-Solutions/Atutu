<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a lead came from, spelled the way this workspace spells it.
 *
 * Nothing in the code branches on a source — a channel can be added, retired or
 * renamed freely — so unlike a status a source carries no system flag meaning:
 * every row is a choice the workspace can change.
 */
class LeadSource extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_lead_sources';

    protected $fillable = [
        'workspace_id',
        'key',
        'label',
        'position',
        'color',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }
}
