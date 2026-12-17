<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowRunLog extends Model
{
    public const UPDATED_AT = null;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'workflow_run_logs';

    protected $fillable = [
        'run_id',
        'step_id',
        'step_type',
        'outcome',
        'detail',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'step_id');
    }
}
