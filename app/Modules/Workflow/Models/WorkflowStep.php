<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowStep extends Model
{
    public const TYPE_TRIGGER = 'trigger';

    public const TYPE_CONDITION = 'condition';

    public const TYPE_ACTION = 'action';

    public const TYPES = [self::TYPE_TRIGGER, self::TYPE_CONDITION, self::TYPE_ACTION];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'workflow_steps';

    protected $fillable = [
        'step_type',
        'position',
        'name',
        'config',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class, 'workflow_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WorkflowRunLog::class, 'step_id');
    }
}
