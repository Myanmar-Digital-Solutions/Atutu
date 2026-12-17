<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status a workspace works its leads through.
 *
 * The row is vocabulary, not a foreign key: `crm_leads.status` stores the key, so
 * a rename or a re-order never touches a stored lead, and a lead written before
 * the workspace configured anything still reads correctly through the defaults in
 * LeadConfigService.
 *
 * `is_workable` is the one meaning a status carries that code depends on — it
 * decides what counts as live in a funnel and what a follow-up queue should chase —
 * which is why it is a column rather than something each screen re-decides.
 */
class LeadStatus extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_lead_statuses';

    protected $fillable = [
        'workspace_id',
        'key',
        'label',
        'position',
        'color',
        'is_workable',
        'is_system',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_workable' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }
}
