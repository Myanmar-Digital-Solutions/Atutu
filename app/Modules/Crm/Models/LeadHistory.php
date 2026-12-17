<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One field on one lead, moved by one person.
 *
 * This is the diff, not the discussion: a status that changed, an owner who
 * handed over, a score a rule rewrote. The suite activity trail keeps the calls,
 * meetings and notes a seller writes on purpose; a row here is written by the
 * save itself, so a lead cannot be edited without leaving evidence of the edit.
 *
 * `old_value` and `new_value` are the readable strings, never serialized PHP: a
 * seller must be able to read the line, and a value that has to be decoded before
 * it can be shown is a value nobody shows.
 */
class LeadHistory extends Model
{
    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_ASSIGNED = 'assigned';

    public const ACTION_SCORED = 'scored';

    public const ACTION_MARKED_DUPLICATE = 'marked_duplicate';

    public const ACTION_MERGED = 'merged';

    public const ACTION_CONVERTED = 'converted';

    public const ACTION_DELETED = 'deleted';

    public const ACTION_RESTORED = 'restored';

    public const ACTIONS = [
        self::ACTION_CREATED,
        self::ACTION_UPDATED,
        self::ACTION_ASSIGNED,
        self::ACTION_SCORED,
        self::ACTION_MARKED_DUPLICATE,
        self::ACTION_MERGED,
        self::ACTION_CONVERTED,
        self::ACTION_DELETED,
        self::ACTION_RESTORED,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_lead_history';

    protected $fillable = [
        'workspace_id',
        'lead_id',
        'actor_member_id',
        'action',
        'field',
        'old_value',
        'new_value',
        'notes',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'actor_member_id');
    }
}
