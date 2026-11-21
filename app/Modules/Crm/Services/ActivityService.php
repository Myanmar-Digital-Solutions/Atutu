<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The trail left behind a lead or a deal.
 *
 * An activity is always attached to something: a call that belongs to nobody is
 * not history. Notes record what happened; a task or meeting is a promise, so it
 * can be late — and being late is a fact the pipeline reports on, not a mood.
 */
class ActivityService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        array $attributes,
        ?Activity $activity = null,
        ?SuiteMember $actor = null,
    ): Activity {
        $title = trim((string) ($attributes['title'] ?? $activity?->title ?? ''));

        if (mb_strlen($title) < 2 || mb_strlen($title) > 160) {
            throw ValidationException::withMessages(['title' => ['An activity needs a title of 2 to 160 characters.']]);
        }

        $kind = (string) ($attributes['kind'] ?? $activity?->kind ?? Activity::KIND_NOTE);

        if (! in_array($kind, Activity::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['An activity is a call, a meeting, a task, an email or a note.']]);
        }

        $dealId = $this->deal($workspace, $attributes['deal_id'] ?? $activity?->deal_id);
        $leadId = $this->lead($workspace, $attributes['lead_id'] ?? $activity?->lead_id);

        if ($dealId === null && $leadId === null) {
            throw ValidationException::withMessages([
                'deal_id' => ['Say which lead or deal this activity belongs to.'],
            ]);
        }

        $fields = [
            'kind' => $kind,
            'title' => $title,
            'notes' => $this->text($attributes['notes'] ?? $activity?->notes, 2000),
            'deal_id' => $dealId,
            'lead_id' => $leadId,
            // The subject pair is the platform's, and it is kept in step with
            // the CRM columns so the same row reads the same way everywhere.
            'subject_type' => $dealId !== null ? SuiteSubjects::DEAL : SuiteSubjects::LEAD,
            'subject_id' => $dealId ?? $leadId,
            'assigned_member_id' => $this->member($workspace, $attributes['assigned_member_id'] ?? $activity?->assigned_member_id),
            'due_at' => $this->moment($attributes['due_at'] ?? $activity?->due_at),
        ];

        if ($activity === null) {
            $fields['workspace_id'] = $workspace->id;
            $fields['created_by'] = $actor?->id;

            return Activity::query()->create($fields)->fresh()->load('deal', 'lead', 'assignee');
        }

        $activity->fill($fields)->save();

        return $activity->fresh()->load('deal', 'lead', 'assignee');
    }

    /**
     * Mark the promise kept. A note has no due date to be late about, so finishing
     * one is the same gesture, recorded the same way.
     */
    public function complete(SuiteWorkspace $workspace, Activity $activity): Activity
    {
        if ($activity->done_at !== null) {
            throw ValidationException::withMessages(['activity' => ['This is already done.']]);
        }

        $activity->forceFill(['done_at' => now()])->save();

        return $activity->fresh()->load('deal', 'lead', 'assignee');
    }

    /**
     * Undo a completion, for the tick that was pressed too fast.
     */
    public function reopen(SuiteWorkspace $workspace, Activity $activity): Activity
    {
        if ($activity->done_at === null) {
            throw ValidationException::withMessages(['activity' => ['This is not done yet.']]);
        }

        $activity->forceFill(['done_at' => null])->save();

        return $activity->fresh();
    }

    /**
     * What is still owed, counted over everything outstanding and handed back
     * soonest first. The counts are not a page: a queue that hides how late the
     * rest of the week is would be a queue nobody plans around.
     *
     * @return array{total: int, overdue: int, soon: int, rows: Collection<int, Activity>}
     */
    public function queue(SuiteWorkspace $workspace, ?SuiteMember $member = null, int $limit = 50): array
    {
        $due = fn () => $this->outstanding($workspace, $member);
        $horizon = Carbon::now()->addDays(3);

        $rows = $due()
            ->orderBy('due_at')
            ->with(['deal', 'lead', 'assignee.user'])
            ->limit(max(1, min($limit, 200)))
            ->get();

        return [
            'total' => $due()->count(),
            'overdue' => $due()->where('due_at', '<', now())->count(),
            'soon' => $due()->whereBetween('due_at', [now(), $horizon])->count(),
            'rows' => $rows,
        ];
    }

    /**
     * @return Builder<Activity>
     */
    private function outstanding(SuiteWorkspace $workspace, ?SuiteMember $member): Builder
    {
        return Activity::query()
            ->selling()
            ->where('workspace_id', $workspace->id)
            ->outstanding()
            ->whereNotNull('due_at')
            ->when($member !== null, fn ($query) => $query->where('assigned_member_id', $member->id));
    }

    private function deal(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $deal = Deal::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($deal === null) {
            throw ValidationException::withMessages(['deal_id' => ['No such deal in this workspace.']]);
        }

        return (int) $deal->id;
    }

    private function lead(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $lead = Lead::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($lead === null) {
            throw ValidationException::withMessages(['lead_id' => ['No such lead in this workspace.']]);
        }

        return (int) $lead->id;
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($member === null) {
            throw ValidationException::withMessages(['assigned_member_id' => ['That person does not hold a seat here.']]);
        }

        return (int) $member->id;
    }

    private function moment(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateTimeString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['due_at' => ['That is not a date and time.']]);
        }
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
