<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a rule did, when it did it and what it touched.
 *
 * A shop that cannot see why a ticket changed colour on its own will switch the
 * automation off, so the reason is stored beside the fact.
 */
class AutomationRun extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_automation_runs';

    protected $fillable = [
        'workspace_id',
        'automation_id',
        'subject_type',
        'subject_id',
        'outcome',
        'detail',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class, 'automation_id');
    }
}
