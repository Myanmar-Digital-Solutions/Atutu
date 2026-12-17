<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rule the shop wrote for itself: when something happens, make these things
 * true.
 *
 * Rules are evaluated by the app that owns the subject, at the end of the change
 * that triggered them — not from a model event — so a rule never acts on a row
 * whose transaction is about to roll back.
 */
class Automation extends Model
{
    public const TRIGGER_CREATED = 'created';

    public const TRIGGER_UPDATED = 'updated';

    public const TRIGGER_SAVED = 'saved';

    /**
     * `saved` is the rule most shops actually want: fire on either side of the
     * change, so one rule covers a new ticket and a ticket that was edited into
     * the condition later.
     *
     * @var list<string>
     */
    public const TRIGGERS = [self::TRIGGER_CREATED, self::TRIGGER_UPDATED, self::TRIGGER_SAVED];

    public const ACTION_SET = 'set';

    public const ACTION_ASSIGN = 'assign';

    public const ACTION_ADD_TAG = 'add_tag';

    public const ACTION_REMOVE_TAG = 'remove_tag';

    public const ACTION_LOG_ACTIVITY = 'log_activity';

    public const ACTION_NOTIFY = 'notify';

    /**
     * @var list<string>
     */
    public const ACTIONS = [
        self::ACTION_SET,
        self::ACTION_ASSIGN,
        self::ACTION_ADD_TAG,
        self::ACTION_REMOVE_TAG,
        self::ACTION_LOG_ACTIVITY,
        self::ACTION_NOTIFY,
    ];

    public const OUTCOME_APPLIED = 'applied';

    public const OUTCOME_PARTIAL = 'partial';

    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_FAILED = 'failed';

    /** An action that throws must not take the user's save down with it. */
    public const MAX_ACTIONS = 8;

    public const MAX_CONDITIONS = 8;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_automations';

    protected $fillable = [
        'workspace_id',
        'app',
        'subject_type',
        'name',
        'trigger',
        'conditions',
        'actions',
        'once_per_record',
        'is_active',
        'position',
        'last_run_at',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'actions' => 'array',
            'once_per_record' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'automation_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Which app's role floor a change to this rule must clear.
     */
    public function appKey(): string
    {
        $app = (string) $this->app;

        return SuiteApps::has($app) ? $app : SuiteApps::BOOKS;
    }
}
