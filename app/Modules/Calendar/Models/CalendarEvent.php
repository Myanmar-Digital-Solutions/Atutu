<?php

namespace App\Modules\Calendar\Models;

use App\Modules\Users\Models\User;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A thing a person or a workspace intends to do on a date: the entry somebody types into
 * the calendar, as opposed to the deadline a vertical already keeps in its own table.
 *
 * Both reach the same screen — `ActivityFeed` folds the vertical rows in beside these —
 * but only this table holds what has no other home: a shift nobody scheduled, an
 * anniversary, a day the office is at a customer's site. Keeping it separate is also what
 * lets a personal entry exist without a workspace, which is why the row is on the platform
 * schema rather than behind the tenant the way a CRM activity is: an individual's calendar
 * has to read before anybody has joined a suite.
 *
 * `source_type` and `source_id` are the other half of the deal. An event copied out of a
 * delivery is written with its origin so the calendar chip opens the delivery instead of a
 * stale duplicate, and so a re-sync can replace its own rows without touching typed ones.
 */
class CalendarEvent extends Model
{
    use SoftDeletes;

    public const KIND_TASK = 'task';

    public const KIND_MEETING = 'meeting';

    public const KIND_SHIFT = 'shift';

    public const KIND_ERRAND = 'errand';

    public const KIND_MILESTONE = 'milestone';

    public const KIND_CLOSURE = 'closure';

    public const KINDS = [
        self::KIND_TASK,
        self::KIND_MEETING,
        self::KIND_SHIFT,
        self::KIND_ERRAND,
        self::KIND_MILESTONE,
        self::KIND_CLOSURE,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_DONE, self::STATUS_CANCELLED];

    public const RECURRENCES = ['daily', 'weekly', 'biweekly', 'monthly', 'yearly'];

    protected $table = 'calendar_events';

    protected $fillable = [
        'uid',
        'title',
        'title_myanmar',
        'description',
        'starts_at',
        'ends_at',
        'all_day',
        'timezone',
        'recurrence',
        'recurrence_until',
        'kind',
        'status',
        'priority',
        'color',
        'location',
        'latitude',
        'longitude',
        'workspace_id',
        'user_id',
        'assigned_to',
        'source_type',
        'source_id',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'recurrence_until' => 'date',
            'all_day' => 'boolean',
            'priority' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'completed_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            // A stable identifier the mobile client keeps across an offline edit: two
            // devices that both created an event reconcile on the uid instead of
            // duplicating it, which a server-assigned id cannot do.
            $event->uid ??= (string) \Illuminate\Support\Str::uuid();
        });
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Rows a viewer may see: their own entries, and the workspace's entries when they are
     * acting inside that workspace. Nothing here guesses at a tenant from a payload —
     * the workspace id comes from the resolved seat.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, ?int $workspaceId, ?int $userId): void
    {
        $query->where(function (Builder $inner) use ($workspaceId, $userId): void {
            if ($workspaceId !== null) {
                $inner->orWhere('workspace_id', $workspaceId);
            }

            if ($userId !== null) {
                $inner->orWhere('user_id', $userId)->orWhere('assigned_to', $userId);
            }
        });
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeBetween(Builder $query, string $from, string $to): void
    {
        // An all-day entry has no time to line up with the window's edges, and an event
        // that started before the month and runs into it is still on the calendar for it.
        $query->where(function (Builder $inner) use ($from, $to): void {
            $inner->whereBetween('starts_at', [$from, $to])
                ->orWhere(function (Builder $overlap) use ($from, $to): void {
                    $overlap->whereNotNull('ends_at')
                        ->where('ends_at', '>=', $from)
                        ->where('starts_at', '<=', $to);
                });
        });
    }

    /**
     * The zone this row keeps its wall clock in. A stored moment is an instant on a UTC
     * clock; what a person meant is the wall time in here, which is why every rendering —
     * the day an event sits on, the moment an agenda prints — passes through this.
     */
    public function zone(): string
    {
        return $this->timezone ?: BurmeseCalendar::LOCAL_TIMEZONE;
    }

    /** The day this event sits on, in the zone the row carries rather than the app's UTC. */
    public function day(): string
    {
        return $this->starts_at->setTimezone($this->zone())->format('Y-m-d');
    }

    /** Occurrences of a repeating event inside a window, expanded without a cron. */
    public function occurrences(string $from, string $to): array
    {
        $zone = $this->zone();

        if (! $this->recurrence) {
            return $this->overlaps($from, $to) ? [$this->starts_at->timestamp] : [];
        }

        $step = match ($this->recurrence) {
            'daily' => '+1 day',
            'weekly' => '+7 days',
            'biweekly' => '+14 days',
            'monthly' => '+1 month',
            'yearly' => '+1 year',
            default => null,
        };

        if ($step === null) {
            return [];
        }

        $until = $this->recurrence_until ? $this->recurrence_until->format('Y-m-d') : null;
        $cursor = $this->starts_at->copy();
        // The window's edges are dates somebody reads in this row's zone, so they are cut
        // here, not on the storage clock: a Yangon morning starts while a UTC calendar is
        // still printing yesterday.
        $floor = \Illuminate\Support\Carbon::parse($from, $zone)->startOfDay();

        // A daily rule over three months is ninety steps; walking from the event's own
        // start is simpler than solving the phase arithmetic and stays bounded because a
        // rule without an end date is capped at the window it is asked about.
        $guard = 0;

        while ($cursor->lt($floor) && $guard++ < 400) {
            $cursor->modify($step);

            // `until` carries a date, and a date means its whole day: the run that lands on
            // it still happens, so the comparison is by day, not by moment.
            if ($until !== null && $cursor->format('Y-m-d') > $until) {
                return [];
            }
        }

        $hits = [];
        $ceiling = \Illuminate\Support\Carbon::parse($to, $zone)->endOfDay();

        while ($cursor->lte($ceiling) && $guard++ < 800) {
            if ($until !== null && $cursor->format('Y-m-d') > $until) {
                break;
            }

            $hits[] = $cursor->timestamp;
            $cursor->modify($step);
        }

        return $hits;
    }

    private function overlaps(string $from, string $to): bool
    {
        $zone = $this->zone();
        $end = $this->ends_at ?? $this->starts_at->copy()->setTimezone($zone)->endOfDay();

        return $this->starts_at->lte(\Illuminate\Support\Carbon::parse($to, $zone)->endOfDay())
            && $end->gte(\Illuminate\Support\Carbon::parse($from, $zone)->startOfDay());
    }

    /** The shape every calendar surface reads — the API, the desk and the mobile client. */
    public function toAlmanac(): array
    {
        $zone = $this->timezone ?: BurmeseCalendar::LOCAL_TIMEZONE;

        return [
            'key' => 'event:'.$this->id,
            'id' => $this->id,
            'uid' => $this->uid,
            'date' => $this->day(),
            'title' => $this->title,
            'title_my' => $this->title_myanmar,
            'kind' => $this->kind,
            'status' => $this->status,
            'priority' => $this->priority,
            'color' => $this->color,
            'all_day' => $this->all_day,
            'starts_at' => $this->starts_at?->setTimezone($zone)->toIso8601String(),
            'ends_at' => $this->ends_at?->setTimezone($zone)->toIso8601String(),
            'location' => $this->location,
            'workspace_id' => $this->workspace_id,
            'app' => 'calendar',
            'label' => ['my' => 'ပြက္ခဒိန်စာရင်း', 'en' => 'Calendar entry'],
            'source' => 'calendar',
            'link' => null,
        ];
    }
}
