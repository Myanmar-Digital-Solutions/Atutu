<?php

namespace App\Modules\Desk\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One shop's answer to "how long do we take?", written by the shop.
 *
 * A policy says who it covers (any urgency, any channel, or the listed ones),
 * what it promises (first reply, resolution, or both), when the clock is actually
 * running (the working week and the daily window, counted in the workspace's own
 * timezone), which statuses stop it, and what a missed promise does to the
 * ticket. Several policies can exist; the lowest position whose criteria fit is
 * the one that speaks, which is what lets a shop write "4 hours for urgent phone
 * calls" above "1 day for everything else".
 */
class SlaPolicy extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAUSED];

    /** A promise may run from one minute to thirty days. */
    public const MIN_TARGET = 1;

    public const MAX_TARGET = 43200;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'desk_sla_policies';

    protected $fillable = [
        'workspace_id',
        'name',
        'status',
        'position',
        'priorities',
        'channels',
        'first_response_mins',
        'resolution_mins',
        'work_week',
        'work_start',
        'work_end',
        'pause_statuses',
        'escalate_priority',
        'escalate_to_member_id',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'priorities' => 'array',
            'channels' => 'array',
            'work_week' => 'array',
            'pause_statuses' => 'array',
            'first_response_mins' => 'integer',
            'resolution_mins' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    /**
     * The person a broken promise is handed to.
     */
    public function escalateTo(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'escalate_to_member_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * @return list<string>
     */
    public function priorities(): array
    {
        return array_values(array_map('strval', $this->priorities ?? []));
    }

    /**
     * @return list<string>
     */
    public function channels(): array
    {
        return array_values(array_map('strval', $this->channels ?? []));
    }

    /**
     * The statuses the clock stops for. An empty list means the shop said so
     * on purpose: a promise that keeps running while the team waits.
     *
     * @return list<string>
     */
    public function pauseStatuses(): array
    {
        if ($this->pause_statuses === null) {
            return [Ticket::STATUS_ON_HOLD];
        }

        return array_values(array_map('strval', $this->pause_statuses));
    }

    /**
     * @return list<int>
     */
    public function workDays(): array
    {
        return array_values(array_map('intval', $this->work_week ?? []));
    }

    /**
     * Whether this policy counts working time rather than wall-clock time.
     */
    public function tracksBusinessHours(): bool
    {
        return $this->workDays() !== [] && $this->work_start !== null && $this->work_end !== null;
    }

    public function worksOn(int $isoDay): bool
    {
        return in_array($isoDay, $this->workDays(), true);
    }

    /**
     * Does this policy have anything to say about this ticket?
     */
    public function matches(Ticket $ticket): bool
    {
        $priorities = $this->priorities();
        $channels = $this->channels();

        return ($priorities === [] || in_array((string) $ticket->priority, $priorities, true))
            && ($channels === [] || in_array((string) $ticket->channel, $channels, true));
    }

    public function pausesOn(Ticket $ticket): bool
    {
        return in_array((string) $ticket->status, $this->pauseStatuses(), true);
    }

    /**
     * A policy is only worth writing if it promises something.
     */
    public function hasTarget(): bool
    {
        return $this->first_response_mins !== null || $this->resolution_mins !== null;
    }
}
