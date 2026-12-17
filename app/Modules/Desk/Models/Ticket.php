<?php

namespace App\Modules\Desk\Models;

use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A conversation with one customer about one problem.
 *
 * The statuses are the life of a promise: open is unclaimed, in progress is
 * being worked, on hold is waiting on the customer, escalated is above the
 * agent's pay grade, resolved says the fix went out, and closed says the
 * customer accepted it. Being late is a fact the dashboard reports on.
 */
class Ticket extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_ESCALATED = 'escalated';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_ON_HOLD,
        self::STATUS_ESCALATED,
        self::STATUS_RESOLVED,
        self::STATUS_CLOSED,
    ];

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_ON_HOLD,
        self::STATUS_ESCALATED,
    ];

    public const PRIORITY_LOW = 'low';

    public const PRIORITY_MEDIUM = 'medium';

    public const PRIORITY_HIGH = 'high';

    public const PRIORITY_URGENT = 'urgent';

    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_MEDIUM,
        self::PRIORITY_HIGH,
        self::PRIORITY_URGENT,
    ];

    /** Where the customer says whether the answer worked. */
    public const SATISFACTION_MIN = 1;

    public const SATISFACTION_MAX = 5;

    /**
     * Hours a promise may live, by the urgency the agent writes on it — the answer
     * used when the workspace has written no policy that covers the ticket.
     */
    public const SLA_HOURS = [
        self::PRIORITY_URGENT => 4,
        self::PRIORITY_HIGH => 8,
        self::PRIORITY_MEDIUM => 24,
        self::PRIORITY_LOW => 72,
    ];

    public const CHANNEL_WEB = 'web';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_PHONE = 'phone';

    public const CHANNEL_WALK_IN = 'walk_in';

    public const CHANNEL_SOCIAL = 'social';

    /** Raised by a customer on the workspace's own public form. */
    public const CHANNEL_PORTAL = 'portal';

    public const CHANNELS = [
        self::CHANNEL_WEB,
        self::CHANNEL_EMAIL,
        self::CHANNEL_PHONE,
        self::CHANNEL_WALK_IN,
        self::CHANNEL_SOCIAL,
        self::CHANNEL_PORTAL,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'desk_tickets';

    protected $fillable = [
        'workspace_id',
        'number',
        'party_id',
        'subject',
        'description',
        'status',
        'priority',
        'channel',
        'assignee_member_id',
        'created_by',
        'due_at',
        'first_response_at',
        'resolved_at',
        'closed_at',
        'resolution',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'first_response_due_at' => 'datetime',
            'resolution_due_at' => 'datetime',
            'first_response_breached_at' => 'datetime',
            'resolution_breached_at' => 'datetime',
            'sla_paused_at' => 'datetime',
            'satisfaction_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'assignee_member_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'created_by');
    }

    public function threads(): HasMany
    {
        return $this->hasMany(Thread::class, 'ticket_id')->orderBy('id');
    }

    /**
     * The policy this ticket's deadlines were measured by, kept so a later edit of
     * the rule cannot rewrite what was promised then.
     */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /**
     * A promise already known to have broken, whether or not the ticket has since
     * been put right.
     */
    public function scopeBreached(Builder $query): Builder
    {
        return $query->where(
            static fn (Builder $q): Builder => $q
                ->whereNotNull('first_response_breached_at')
                ->orWhereNotNull('resolution_breached_at'),
        );
    }

    /**
     * The tickets whose customer said something about the answer. Everything else
     * is silence, which is not the same as a low mark.
     */
    public function scopeRated(Builder $query): Builder
    {
        return $query->whereNotNull('satisfaction_rating');
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function isBreached(): bool
    {
        return $this->first_response_breached_at !== null || $this->resolution_breached_at !== null;
    }

    /**
     * Whether the clock is stopped at the moment the ticket is read.
     */
    public function isOnHold(): bool
    {
        return $this->sla_paused_at !== null;
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null
            && in_array($this->status, self::OPEN_STATUSES, true)
            && $this->due_at->isPast();
    }
}
