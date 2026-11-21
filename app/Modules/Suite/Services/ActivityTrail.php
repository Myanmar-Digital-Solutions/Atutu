<?php

namespace App\Modules\Suite\Services;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The trail every app writes into and reads back from.
 *
 * A call logged against a deal, a note left on a ticket and a promise to chase
 * an unpaid invoice are one kind of thing, so they are one kind of row: the
 * record CRM already kept, widened rather than copied. Two activity tables
 * would mean two answers to "what happened with this customer", and the second
 * answer is the one nobody reads.
 *
 * An activity always hangs off a subject. A note about nothing is not history.
 */
class ActivityTrail
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function log(
        SuiteWorkspace $workspace,
        ?SuiteMember $actor,
        string $token,
        int $subjectId,
        array $attributes,
    ): Activity {
        $subject = SuiteSubjects::found($workspace, $token, $subjectId);

        $kind = (string) ($attributes['kind'] ?? Activity::KIND_NOTE);

        if (! in_array($kind, Activity::KINDS, true)) {
            throw ValidationException::withMessages([
                'kind' => ['An activity is a call, a meeting, a task, an email or a note.'],
            ]);
        }

        $title = trim((string) ($attributes['title'] ?? ''));

        if (mb_strlen($title) < 2 || mb_strlen($title) > 160) {
            throw ValidationException::withMessages(['title' => ['An activity needs a title of 2 to 160 characters.']]);
        }

        $notes = trim((string) ($attributes['notes'] ?? ''));
        $assignee = $this->member($workspace, $attributes['assigned_member_id'] ?? null);
        $dueAt = $this->moment($attributes['due_at'] ?? null);

        // A lead or a deal is recorded the way CRM has always recorded it, so
        // the two columns that carry the referential integrity stay filled.
        $legacy = match ($token) {
            SuiteSubjects::LEAD => ['lead_id' => $subject->id],
            SuiteSubjects::DEAL => ['deal_id' => $subject->id],
            default => [],
        };

        $activity = Activity::query()->create(array_merge([
            'workspace_id' => $workspace->id,
            'kind' => $kind,
            'title' => $title,
            'notes' => $notes === '' ? null : mb_substr($notes, 0, 2000),
            'subject_type' => $token,
            'subject_id' => $subject->id,
            'assigned_member_id' => $assignee,
            'due_at' => $dueAt,
            'created_by' => $actor?->id,
        ], $legacy));

        return $activity->fresh()->load(['deal', 'lead', 'assignee.user']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(SuiteWorkspace $workspace, Activity $activity, array $attributes): Activity
    {
        $fields = [];

        if (array_key_exists('title', $attributes)) {
            $title = trim((string) $attributes['title']);

            if (mb_strlen($title) < 2 || mb_strlen($title) > 160) {
                throw ValidationException::withMessages(['title' => ['An activity needs a title of 2 to 160 characters.']]);
            }

            $fields['title'] = $title;
        }

        if (array_key_exists('notes', $attributes)) {
            $notes = trim((string) $attributes['notes']);
            $fields['notes'] = $notes === '' ? null : mb_substr($notes, 0, 2000);
        }

        if (array_key_exists('kind', $attributes)) {
            $kind = (string) $attributes['kind'];

            if (! in_array($kind, Activity::KINDS, true)) {
                throw ValidationException::withMessages(['kind' => ['That is not a kind of activity.']]);
            }

            $fields['kind'] = $kind;
        }

        if (array_key_exists('due_at', $attributes)) {
            $fields['due_at'] = $this->moment($attributes['due_at']);
        }

        if (array_key_exists('assigned_member_id', $attributes)) {
            $fields['assigned_member_id'] = $this->member($workspace, $attributes['assigned_member_id']);
        }

        if ($fields !== []) {
            $activity->fill($fields)->save();
        }

        return $activity->fresh()->load(['deal', 'lead', 'assignee.user']);
    }

    public function mark(Activity $activity, bool $done): Activity
    {
        if ($done && $activity->done_at !== null) {
            throw ValidationException::withMessages(['activity' => ['This is already done.']]);
        }

        if (! $done && $activity->done_at === null) {
            throw ValidationException::withMessages(['activity' => ['This is not done yet.']]);
        }

        $activity->forceFill(['done_at' => $done ? now() : null])->save();

        return $activity->fresh()->load(['deal', 'lead', 'assignee.user']);
    }

    /**
     * The whole trail of one record, newest first — the answer to "what has
     * happened with this customer", across every app that wrote it.
     *
     * @return Collection<int, Activity>
     */
    public function about(SuiteWorkspace $workspace, string $token, int $subjectId, int $limit = 50): Collection
    {
        return Activity::query()
            ->about($token, $subjectId)
            ->with(['deal', 'lead', 'assignee.user'])
            ->where('workspace_id', $workspace->id)
            ->latest('id')
            ->limit(max(1, min($limit, 200)))
            ->get();
    }

    /**
     * The workspace-wide feed an app or a screen pages through.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Activity>
     */
    public function feed(SuiteWorkspace $workspace, array $filters = []): Builder
    {
        $query = Activity::query()
            ->with(['deal', 'lead', 'assignee.user'])
            ->where('workspace_id', $workspace->id);

        foreach (['kind', 'assigned_member_id'] as $key) {
            if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                $query->where($key, (string) $filters[$key]);
            }
        }

        if (($filters['subject_type'] ?? null) !== null && ($filters['subject_id'] ?? null) !== null) {
            $query->about((string) $filters['subject_type'], (int) $filters['subject_id']);
        }

        $state = (string) ($filters['state'] ?? 'all');

        if ($state === 'open') {
            $query->outstanding();
        } elseif ($state === 'done') {
            $query->whereNotNull('done_at');
        } elseif ($state === 'overdue') {
            $query->outstanding()->whereNotNull('due_at')->where('due_at', '<', now());
        }

        return $query->orderByRaw('due_at is null, due_at desc, id desc');
    }

    /**
     * What is still owed across the whole workspace, not just the pipeline: the
     * follow-up a ticket promised counts as much as the call a deal did.
     *
     * @return array{total: int, overdue: int, soon: int, by_app: array<string, int>}
     */
    public function outstanding(SuiteWorkspace $workspace, int $within = 1000): array
    {
        $due = Activity::query()
            ->where('workspace_id', $workspace->id)
            ->outstanding()
            ->whereNotNull('due_at');

        $total = (clone $due)->count();
        $overdue = (clone $due)->where('due_at', '<', now())->count();
        $soon = (clone $due)->whereBetween('due_at', [now(), Carbon::now()->addDays(3)])->count();

        $byApp = [];

        foreach ($due->limit(max(1, min($within, 5000)))->get(['id', 'subject_type', 'lead_id', 'deal_id']) as $row) {
            $app = $row->appKey();
            $byApp[$app] = ($byApp[$app] ?? 0) + 1;
        }

        return [
            'total' => $total,
            'overdue' => $overdue,
            'soon' => $soon,
            'by_app' => $byApp,
        ];
    }

    /**
     * The shape the CRM endpoints already hand out, plus the subject — so one
     * payload serves every app reading the same rows.
     *
     * @return array<string, mixed>
     */
    public static function present(Activity $activity): array
    {
        return array_merge(CrmPayload::activity($activity), [
            'subject' => $activity->subjectSummary(),
            'app' => $activity->appKey(),
        ]);
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($member === null) {
            throw ValidationException::withMessages([
                'assigned_member_id' => ['That person does not hold a seat here.'],
            ]);
        }

        return (int) $member->id;
    }

    private function moment(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['due_at' => ['That is not a date and time.']]);
        }
    }
}
