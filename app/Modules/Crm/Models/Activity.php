<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Everything anybody in the workspace did about anything: a call, a meeting, a
 * promise to follow up.
 *
 * This is the platform's single activity record, not CRM's private one. It began
 * here and was widened rather than duplicated, because a note on a ticket and a
 * note on a deal are the same gesture kept in two places is history nobody can
 * read back in order.
 *
 * An activity always hangs off something. For a lead or a deal it hangs off the
 * CRM column that names it; for everything else it hangs off the subject pair the
 * platform primitives use, so one table answers "everything done about #42".
 */
class Activity extends Model
{
    public const KIND_CALL = 'call';

    public const KIND_MEETING = 'meeting';

    public const KIND_TASK = 'task';

    public const KIND_NOTE = 'note';

    public const KIND_EMAIL = 'email';

    public const KINDS = [
        self::KIND_CALL,
        self::KIND_MEETING,
        self::KIND_TASK,
        self::KIND_NOTE,
        self::KIND_EMAIL,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_activities';

    protected $fillable = [
        'workspace_id',
        'kind',
        'title',
        'notes',
        'subject_type',
        'subject_id',
        'deal_id',
        'lead_id',
        'assigned_member_id',
        'due_at',
        'done_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'due_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'assigned_member_id');
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereNull('done_at');
    }

    /**
     * The subject this activity hangs off: the CRM columns when it is a lead or
     * a deal, the platform pair for everything else. A row written before the
     * split has no subject columns, so the two old columns still answer it.
     */
    public function subjectToken(): ?string
    {
        $token = (string) $this->subject_type;

        if ($token !== '' && SuiteSubjects::has($token)) {
            return $token;
        }

        // A row written without a subject still names one through the CRM
        // columns it was built with.
        if ($this->deal_id !== null) {
            return SuiteSubjects::DEAL;
        }

        return $this->lead_id !== null ? SuiteSubjects::LEAD : null;
    }

    public function subjectId(): ?int
    {
        $token = $this->subjectToken();

        if ($token === null) {
            return null;
        }

        if ($this->subject_id !== null) {
            return (int) $this->subject_id;
        }

        return (int) ($token === SuiteSubjects::LEAD ? $this->lead_id : $this->deal_id);
    }

    /**
     * The record itself, resolved through the platform registry so this model
     * never has to know what a ticket or an invoice is.
     */
    public function subject(): ?Model
    {
        $token = $this->subjectToken();
        $id = $this->subjectId();
        $workspace = $this->workspace;

        return $token === null || $id === null || $workspace === null
            ? null
            : SuiteSubjects::find($workspace, $token, $id);
    }

    /**
     * Which app's role floor an edit of this activity must clear. A CRM note is
     * a CRM edit even though every app writes into the same table.
     */
    public function appKey(): string
    {
        $token = $this->subjectToken();

        return $token === null ? SuiteApps::CRM : SuiteSubjects::app($token);
    }

    /**
     * Only the sales trail: what CRM lists, so a note added to a support ticket
     * does not appear in a pipeline.
     */
    public function scopeSelling(Builder $query): Builder
    {
        return $query->where(static fn ($q) => $q
            ->whereIn('subject_type', [SuiteSubjects::LEAD, SuiteSubjects::DEAL])
            ->orWhereNull('subject_type'));
    }

    /**
     * Every activity on one record, whichever app wrote it.
     */
    public function scopeAbout(Builder $query, string $token, int $subjectId): Builder
    {
        return $query->where(static function ($q) use ($token, $subjectId) {
            $q->where(
                static fn ($pair) => $pair
                    ->where('subject_type', $token)
                    ->where('subject_id', $subjectId),
            );

            if (in_array($token, [SuiteSubjects::LEAD, SuiteSubjects::DEAL], true)) {
                $column = $token === SuiteSubjects::LEAD ? 'lead_id' : 'deal_id';

                $q->orWhere(static fn ($legacy) => $legacy
                    ->where($column, $subjectId)
                    ->whereNull('subject_type'));
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function subjectSummary(): array
    {
        $token = $this->subjectToken();

        return [
            'type' => $token,
            'id' => $this->subjectId(),
            'label' => $token === null ? null : SuiteSubjects::label($token),
        ];
    }

    /**
     * Only a promised action can be late: a note records what already happened.
     */
    public function isOverdue(): bool
    {
        return $this->due_at !== null
            && $this->done_at === null
            && $this->due_at->lt(now());
    }
}
