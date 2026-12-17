<?php

namespace App\Modules\Suite\Services;

use App\Modules\Crm\Models\Activity;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Suite\Models\Automation;
use App\Modules\Suite\Models\AutomationRun;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Models\Tag;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\FilterGrammar;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * The rules a shop writes for itself: when this happens, make these true.
 *
 * A rule runs at the end of the change that triggered it, called by the app that
 * owns the record — never from a model event. That ordering is the whole design:
 * a rule that fired inside a transaction which then rolled back would have
 * tagged, assigned or notified a state that never existed.
 *
 * Conditions are read from the row in hand, so a rule about a ticket means the
 * ticket the person just saved, not the ticket as it was when the page opened.
 * Actions are the narrow set the platform can perform on any subject; a rule
 * cannot reach a column the app has not offered it, and certainly not an amount
 * in the ledger, which is posted by the ledger and nothing else.
 */
class AutomationService
{
    public function __construct(
        private readonly TagService $tags,
        private readonly ActivityTrail $trail,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Automation $rule = null): Automation
    {
        $token = (string) ($attributes['subject_type'] ?? $rule?->subject_type ?? '');

        if (! SuiteSubjects::has($token)) {
            throw ValidationException::withMessages([
                'subject_type' => ['No rule can watch that kind of record.'],
            ]);
        }

        $name = trim((string) ($attributes['name'] ?? $rule?->name ?? ''));

        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['A rule needs a name of 3 to 80 characters.']]);
        }

        $clash = Automation::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($rule !== null, fn ($query) => $query->whereKeyNot($rule->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['name' => ['This workspace already keeps a rule by that name.']]);
        }

        $trigger = (string) ($attributes['trigger'] ?? $rule?->trigger ?? Automation::TRIGGER_SAVED);

        if (! in_array($trigger, Automation::TRIGGERS, true)) {
            throw ValidationException::withMessages(['trigger' => ['A rule watches a record being created, updated, or either.']]);
        }

        $conditions = FilterGrammar::compile($workspace, $token, (array) ($attributes['conditions'] ?? $rule?->conditions ?? []), Automation::MAX_CONDITIONS);
        $actions = $this->actions($workspace, $token, (array) ($attributes['actions'] ?? $rule?->actions ?? []));

        $fields = [
            'app' => SuiteSubjects::app($token),
            'subject_type' => $token,
            'name' => $name,
            'trigger' => $trigger,
            'conditions' => $conditions,
            'actions' => $actions,
            'once_per_record' => (bool) ($attributes['once_per_record'] ?? $rule?->once_per_record ?? false),
            'is_active' => array_key_exists('is_active', $attributes)
                ? (bool) $attributes['is_active']
                : (bool) ($rule?->is_active ?? true),
            'position' => (int) ($attributes['position'] ?? $rule?->position ?? $this->nextPosition($workspace, $token)),
        ];

        if ($rule === null) {
            $fields['workspace_id'] = $workspace->id;

            return Automation::query()->create($fields);
        }

        $rule->fill($fields)->save();

        return $rule->fresh();
    }

    /**
     * Run the rules that watch this subject, after the app has saved it.
     *
     * @return array{watched: int, applied: list<int>, partial: list<int>, failed: list<int>, skipped: list<int>}
     */
    public function fire(
        SuiteWorkspace $workspace,
        string $token,
        int $subjectId,
        string $trigger,
        ?SuiteMember $actor = null,
    ): array {
        $empty = ['watched' => 0, 'applied' => [], 'partial' => [], 'failed' => [], 'skipped' => []];

        if (! SuiteSubjects::has($token) || ! in_array($trigger, [Automation::TRIGGER_CREATED, Automation::TRIGGER_UPDATED], true)) {
            return $empty;
        }

        $rules = Automation::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->active()
            ->where(fn ($query) => $query
                ->where('trigger', $trigger)
                ->orWhere('trigger', Automation::TRIGGER_SAVED))
            ->orderBy('position')
            ->orderBy('id')
            ->limit(20)
            ->get();

        if ($rules->isEmpty()) {
            return $empty;
        }

        $subject = SuiteSubjects::find($workspace, $token, $subjectId);

        if ($subject === null) {
            return $empty;
        }

        $facts = SuiteSubjects::facts($subject, $workspace, $token);
        $summary = ['watched' => $rules->count(), 'applied' => [], 'partial' => [], 'failed' => [], 'skipped' => []];

        foreach ($rules as $rule) {
            $outcome = $this->run($workspace, $rule, $token, $subject, $facts, $actor);

            $summary[match ($outcome) {
                Automation::OUTCOME_APPLIED => 'applied',
                Automation::OUTCOME_PARTIAL => 'partial',
                Automation::OUTCOME_SKIPPED => 'skipped',
                default => 'failed',
            }][] = (int) $rule->id;
        }

        return $summary;
    }

    /**
     * The one call an app makes after it has saved a record.
     *
     * A rule is convenience, never a dependency: whatever a rule does wrong is
     * written to the run log and the app's own save still stands.
     */
    public function record(SuiteWorkspace $workspace, string $token, int $subjectId, bool $isNew, ?SuiteMember $actor = null): void
    {
        try {
            $this->fire(
                $workspace,
                $token,
                $subjectId,
                $isNew ? Automation::TRIGGER_CREATED : Automation::TRIGGER_UPDATED,
                $actor,
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return Collection<int, Automation>
     */
    public function catalogue(SuiteWorkspace $workspace, ?string $token = null): Collection
    {
        return Automation::query()
            ->withCount('runs')
            ->where('workspace_id', $workspace->id)
            ->when($token !== null, fn ($query) => $query->where('subject_type', $token))
            ->orderBy('subject_type')
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, AutomationRun>
     */
    public function history(SuiteWorkspace $workspace, Automation $rule, int $limit = 50): Collection
    {
        return AutomationRun::query()
            ->where('workspace_id', $workspace->id)
            ->where('automation_id', $rule->id)
            ->latest('id')
            ->limit(max(1, min($limit, 200)))
            ->get();
    }

    public function remove(SuiteWorkspace $workspace, Automation $rule): void
    {
        AutomationRun::query()->where('automation_id', $rule->id)->delete();
        $rule->delete();
    }

    /**
     * One rule against one row. Returns the outcome it recorded.
     *
     * @param  array<string, mixed>  $facts
     */
    private function run(
        SuiteWorkspace $workspace,
        Automation $rule,
        string $token,
        Model $subject,
        array $facts,
        ?SuiteMember $actor,
    ): string {
        if ($rule->once_per_record && AutomationRun::query()
            ->where('automation_id', $rule->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subject->id)
            ->whereIn('outcome', [Automation::OUTCOME_APPLIED, Automation::OUTCOME_PARTIAL])
            ->exists()
        ) {
            return Automation::OUTCOME_SKIPPED;
        }

        $conditions = FilterGrammar::read($workspace, $token, (array) $rule->conditions);

        if (! FilterGrammar::matches($facts, $conditions)) {
            return Automation::OUTCOME_SKIPPED;
        }

        $notes = [];
        $failed = 0;

        foreach ((array) $rule->actions as $action) {
            if (! is_array($action)) {
                continue;
            }

            try {
                $notes[] = $this->perform($workspace, $token, $subject, $action, $actor);
            } catch (\Throwable $exception) {
                $failed++;
                $notes[] = $action['type'].' failed: '.mb_substr($exception->getMessage(), 0, 120);
            }
        }

        $outcome = match (true) {
            $failed === 0 => Automation::OUTCOME_APPLIED,
            $failed >= count($notes) => Automation::OUTCOME_FAILED,
            default => Automation::OUTCOME_PARTIAL,
        };

        BusinessSchema::transaction(function () use ($workspace, $rule, $token, $subject, $outcome, $notes) {
            AutomationRun::query()->create([
                'workspace_id' => $workspace->id,
                'automation_id' => $rule->id,
                'subject_type' => $token,
                'subject_id' => $subject->id,
                'outcome' => $outcome,
                'detail' => mb_substr(implode('; ', array_filter($notes)), 0, 500),
            ]);

            Automation::query()->whereKey($rule->id)->update([
                'last_run_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function perform(
        SuiteWorkspace $workspace,
        string $token,
        Model $subject,
        array $action,
        ?SuiteMember $actor,
    ): string {
        $type = (string) ($action['type'] ?? '');

        return match ($type) {
            Automation::ACTION_SET => $this->setField($token, $subject, $action),
            Automation::ACTION_ASSIGN => $this->assign($workspace, $token, $subject, $action),
            Automation::ACTION_ADD_TAG => $this->tag($workspace, $token, $subject, $action, true),
            Automation::ACTION_REMOVE_TAG => $this->tag($workspace, $token, $subject, $action, false),
            Automation::ACTION_LOG_ACTIVITY => $this->logActivity($workspace, $token, $subject, $action, $actor),
            Automation::ACTION_NOTIFY => $this->notify($workspace, $token, $subject, $action, $actor),
            default => throw ValidationException::withMessages(['actions' => ['A rule cannot perform that action.']]),
        };
    }

    /**
     * One action against one subject, on the same vocabulary rules use.
     *
     * Public so the workflow engine executes its action steps through the exact
     * same code path as a flat rule — a workflow may not do anything a rule could
     * not, especially not reach the ledger.
     *
     * @param  array<string, mixed>  $action
     */
    public function executeAction(SuiteWorkspace $workspace, string $token, Model $subject, array $action, ?SuiteMember $actor = null): string
    {
        return $this->perform($workspace, $token, $subject, $action, $actor);
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function setField(string $token, Model $subject, array $action): string
    {
        $field = (string) ($action['field'] ?? '');

        if (! in_array($field, SuiteSubjects::writable($token), true)) {
            throw ValidationException::withMessages([
                'actions' => [sprintf('A rule may not write the %s of a %s.', $field, strtolower(SuiteSubjects::label($token)))],
            ]);
        }

        $value = $action['value'] ?? null;

        if (is_array($value)) {
            $value = implode(',', $value);
        }

        // Setting a field to what it already is writes nothing, which is the
        // difference between a rule that is calm and one that re-saves rows.
        if ((string) $subject->getAttribute($field) === (string) $value) {
            return "left {$field} as ".$value;
        }

        $subject->forceFill([$field => $value])->save();

        return "{$field} set to ".$value;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function assign(SuiteWorkspace $workspace, string $token, Model $subject, array $action): string
    {
        $column = SuiteSubjects::ownerColumn($token);

        if ($column === null) {
            throw ValidationException::withMessages([
                'actions' => [sprintf('A %s is not assigned to anyone.', strtolower(SuiteSubjects::label($token)))],
            ]);
        }

        $memberId = $this->memberId($workspace, $action['member_id'] ?? $action['assignee_member_id'] ?? null, $subject, $token);

        if ($memberId === null) {
            throw ValidationException::withMessages(['actions' => ['Say who the rule should hand this to.']]);
        }

        if ((int) $subject->getAttribute($column) === $memberId) {
            return 'left it with the same person';
        }

        $subject->forceFill([$column => $memberId])->save();

        return 'assigned to seat '.$memberId;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function tag(SuiteWorkspace $workspace, string $token, Model $subject, array $action, bool $attach): string
    {
        $name = trim((string) ($action['name'] ?? $action['tag'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['actions' => ['A rule needs a tag to work with.']]);
        }

        if ($attach) {
            $this->tags->attach($workspace, $token, (int) $subject->id, $name, $this->systemActor($workspace));

            return 'tagged '.$name;
        }

        $tag = Tag::query()
            ->where('workspace_id', $workspace->id)
            ->where('slug', Tag::slugFor($name))
            ->first();

        if ($tag === null) {
            return 'nothing to untag';
        }

        return $this->tags->detach($workspace, $token, (int) $subject->id, (int) $tag->id)
            ? 'untagged '.$name
            : 'was not tagged '.$name;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function logActivity(SuiteWorkspace $workspace, string $token, Model $subject, array $action, ?SuiteMember $actor): string
    {
        $title = trim((string) ($action['title'] ?? ''));

        if ($title === '') {
            throw ValidationException::withMessages(['actions' => ['A rule that leaves a note has to say what it says.']]);
        }

        $hours = (int) ($action['due_in_hours'] ?? 0);

        $this->trail->log($workspace, $actor, $token, (int) $subject->id, [
            'kind' => (string) ($action['kind'] ?? Activity::KIND_TASK),
            'title' => mb_substr($title, 0, 160),
            'notes' => (string) ($action['notes'] ?? ''),
            'due_at' => $hours > 0 ? now()->addHours($hours) : null,
            'assigned_member_id' => $action['assigned_member_id'] ?? null,
        ]);

        return 'logged a follow-up';
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function notify(SuiteWorkspace $workspace, string $token, Model $subject, array $action, ?SuiteMember $actor): string
    {
        $to = (string) ($action['to'] ?? 'assignee');
        $memberId = null;

        if ($to === 'member') {
            $memberId = (int) ($action['member_id'] ?? 0);
        } elseif ($to === 'actor') {
            $memberId = $actor?->id;
        } else {
            $column = match ($to) {
                'assignee' => SuiteSubjects::ownerColumn($token),
                default => null,
            };

            $memberId = $column === null ? null : (int) $subject->getAttribute($column);
        }

        $member = $memberId === null || $memberId <= 0
            ? null
            : SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($memberId)->first();

        if ($member?->user === null) {
            return 'nobody to tell';
        }

        $this->notifications->notify(
            $member->user,
            'suite.automation',
            mb_substr((string) ($action['title'] ?? sprintf('%s needs you', SuiteSubjects::label($token))), 0, 160),
            mb_substr((string) ($action['body'] ?? sprintf(
                '%s "%s" changed in %s.',
                SuiteSubjects::label($token),
                SuiteSubjects::title($subject, $token),
                $workspace->name,
            )), 0, 500),
            ['subject_type' => $token, 'subject_id' => (int) $subject->id, 'workspace_id' => (int) $workspace->id],
        );

        return 'told a person';
    }

    /**
     * An action runs without a logged-in person half the time, so the rule's own
     * workspace owner stands in for the tag it creates.
     */
    private function systemActor(SuiteWorkspace $workspace): SuiteMember
    {
        $member = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('role', SuiteMember::ROLE_OWNER)
            ->orderBy('id')
            ->first();

        if ($member === null) {
            throw new ModelNotFoundException('This workspace has no owner to credit a rule to.');
        }

        return $member;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function memberId(SuiteWorkspace $workspace, mixed $given, Model $subject, string $token): ?int
    {
        if (is_string($given) && $given === 'actor') {
            return null;
        }

        $id = (int) $given;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($member === null) {
            throw ValidationException::withMessages([
                'actions' => ['That seat is not in this workspace, so the rule cannot hand work to it.'],
            ]);
        }

        return (int) $member->id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function actions(SuiteWorkspace $workspace, string $token, array $raw): array
    {
        if ($raw === []) {
            throw ValidationException::withMessages(['actions' => ['A rule has to do something.']]);
        }

        if (count($raw) > Automation::MAX_ACTIONS) {
            throw ValidationException::withMessages([
                'actions' => [sprintf('A rule performs %d actions at most.', Automation::MAX_ACTIONS)],
            ]);
        }

        $writable = SuiteSubjects::writable($token);
        $compiled = [];

        foreach (array_values($raw) as $index => $action) {
            if (! is_array($action)) {
                throw ValidationException::withMessages([
                    "actions.{$index}" => ['Each action names a type and the fields it needs.'],
                ]);
            }

            $type = (string) ($action['type'] ?? '');

            if (! in_array($type, Automation::ACTIONS, true)) {
                throw ValidationException::withMessages([
                    "actions.{$index}.type" => ['That is not an action a rule can perform.'],
                ]);
            }

            $compiled[] = match ($type) {
                Automation::ACTION_SET => $this->compileSet($index, $action, $writable, $token),
                Automation::ACTION_ASSIGN => $this->compileAssign($workspace, $index, $action, $token),
                Automation::ACTION_ADD_TAG, Automation::ACTION_REMOVE_TAG => $this->compileTag($index, $action, $type),
                Automation::ACTION_LOG_ACTIVITY => $this->compileActivity($workspace, $index, $action),
                default => $this->compileNotify($workspace, $index, $action, $token),
            };
        }

        return $compiled;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  list<string>  $writable
     * @return array<string, mixed>
     */
    private function compileSet(int $index, array $action, array $writable, string $token): array
    {
        $field = trim((string) ($action['field'] ?? ''));

        if (! in_array($field, $writable, true)) {
            throw ValidationException::withMessages([
                "actions.{$index}.field" => [sprintf(
                    'A rule may set %s on a %s.',
                    $writable === [] ? 'nothing' : implode(', ', $writable),
                    strtolower(SuiteSubjects::label($token)),
                )],
            ]);
        }

        $value = $action['value'] ?? null;

        if ($value === null || is_array($value) || $value === '' || is_bool($value)) {
            $value = is_bool($value) ? (int) $value : $value;
        }

        if ($value === null || $value === '' || is_array($value)) {
            throw ValidationException::withMessages(["actions.{$index}.value" => ['Say what to set it to.']]);
        }

        return ['type' => Automation::ACTION_SET, 'field' => $field, 'value' => (string) $value];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function compileAssign(SuiteWorkspace $workspace, int $index, array $action, string $token): array
    {
        if (SuiteSubjects::ownerColumn($token) === null) {
            throw ValidationException::withMessages([
                "actions.{$index}" => [sprintf('A %s is not handed to a person.', strtolower(SuiteSubjects::label($token)))],
            ]);
        }

        $memberId = (int) ($action['member_id'] ?? $action['assignee_member_id'] ?? 0);

        if ($memberId <= 0 || SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($memberId)->doesntExist()) {
            throw ValidationException::withMessages([
                "actions.{$index}.member_id" => ['Choose someone with a seat in this workspace.'],
            ]);
        }

        return ['type' => Automation::ACTION_ASSIGN, 'member_id' => $memberId];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function compileTag(int $index, array $action, string $type): array
    {
        $name = trim((string) ($action['name'] ?? $action['tag'] ?? ''));

        if (mb_strlen($name) < 1 || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(["actions.{$index}.name" => ['A tag is between 1 and 60 characters.']]);
        }

        return ['type' => $type, 'name' => $name];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function compileActivity(SuiteWorkspace $workspace, int $index, array $action): array
    {
        $title = trim((string) ($action['title'] ?? ''));

        if (mb_strlen($title) < 2 || mb_strlen($title) > 160) {
            throw ValidationException::withMessages([
                "actions.{$index}.title" => ['The note a rule leaves needs a title of 2 to 160 characters.'],
            ]);
        }

        $kind = (string) ($action['kind'] ?? Activity::KIND_TASK);

        if (! in_array($kind, Activity::KINDS, true)) {
            throw ValidationException::withMessages(["actions.{$index}.kind" => ['That is not a kind of activity.']]);
        }

        $hours = (int) ($action['due_in_hours'] ?? 0);

        if ($hours < 0 || $hours > 8760) {
            throw ValidationException::withMessages([
                "actions.{$index}.due_in_hours" => ['A follow-up is owed within a year at most.'],
            ]);
        }

        $assignee = (int) ($action['assigned_member_id'] ?? 0);

        if ($assignee > 0 && SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($assignee)->doesntExist()) {
            throw ValidationException::withMessages([
                "actions.{$index}.assigned_member_id" => ['That seat is not in this workspace.'],
            ]);
        }

        return array_filter([
            'type' => Automation::ACTION_LOG_ACTIVITY,
            'title' => $title,
            'kind' => $kind,
            'notes' => trim((string) ($action['notes'] ?? '')) ?: null,
            'due_in_hours' => $hours > 0 ? $hours : null,
            'assigned_member_id' => $assignee > 0 ? $assignee : null,
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function compileNotify(SuiteWorkspace $workspace, int $index, array $action, string $token): array
    {
        $to = (string) ($action['to'] ?? 'assignee');

        if (! in_array($to, ['assignee', 'actor', 'member'], true)) {
            throw ValidationException::withMessages([
                "actions.{$index}.to" => ['Tell the person it is with, whoever just saved it, or someone you name.'],
            ]);
        }

        if ($to === 'assignee' && SuiteSubjects::ownerColumn($token) === null) {
            throw ValidationException::withMessages([
                "actions.{$index}.to" => [sprintf('A %s is not held by anyone, so there is nobody to tell.', strtolower(SuiteSubjects::label($token)))],
            ]);
        }

        $memberId = (int) ($action['member_id'] ?? 0);

        if ($to === 'member') {
            if ($memberId <= 0 || SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($memberId)->doesntExist()) {
                throw ValidationException::withMessages([
                    "actions.{$index}.member_id" => ['Choose someone with a seat in this workspace.'],
                ]);
            }
        }

        $title = trim((string) ($action['title'] ?? ''));

        if (mb_strlen($title) > 160) {
            throw ValidationException::withMessages(["actions.{$index}.title" => ['Keep the headline under 160 characters.']]);
        }

        return array_filter([
            'type' => Automation::ACTION_NOTIFY,
            'to' => $to,
            'member_id' => $to === 'member' ? $memberId : null,
            'title' => $title === '' ? null : $title,
            'body' => trim((string) ($action['body'] ?? '')) ?: null,
        ], static fn ($value): bool => $value !== null);
    }

    private function nextPosition(SuiteWorkspace $workspace, string $token): int
    {
        return (int) Automation::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->max('position') + 1;
    }
}
