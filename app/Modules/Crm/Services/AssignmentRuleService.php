<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\AssignmentRule;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dealing new records out among the seats that work them.
 *
 * Two ways to share, because two kinds of shop ask for them: take turns, which is
 * what a team that trusts each other to be equally good wants; or give it to
 * whoever is holding the least, which is what a team where one person is already
 * drowning wants. Both are only ever a *suggestion to the create path* — a lead a
 * person named an owner for keeps that owner, and a rule never re-hands-out
 * something somebody already chose.
 *
 * The pool is checked every time rather than trusted. A seat that was suspended,
 * downgraded to viewer or left the workspace is not in it any more, and the next
 * person in line takes the turn, so a rule cannot quietly park forty leads with
 * somebody who no longer works there.
 */
class AssignmentRuleService
{
    public const MAX_RULES = 40;

    private const CURSPAN = 1000000;

    /**
     * @return Collection<int, AssignmentRule>
     */
    public function catalogue(SuiteWorkspace $workspace, ?string $subject = null): Collection
    {
        return AssignmentRule::query()
            ->where('workspace_id', $workspace->id)
            ->when($subject !== null, fn ($query) => $query->where('subject', $subject))
            ->orderBy('subject')
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?AssignmentRule $rule = null): AssignmentRule
    {
        $subject = (string) ($attributes['subject'] ?? $rule?->subject ?? AssignmentRule::SUBJECT_LEAD);

        if (! in_array($subject, AssignmentRule::SUBJECTS, true)) {
            throw ValidationException::withMessages(['subject' => ['Only a lead or a deal is dealt out by a rule.']]);
        }

        $name = trim((string) ($attributes['name'] ?? $rule?->name ?? ''));

        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => ['A rule needs a name of 3 to 120 characters.']]);
        }

        if (AssignmentRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject', $subject)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($rule !== null, fn ($query) => $query->whereKeyNot($rule->id))
            ->exists()
        ) {
            throw ValidationException::withMessages(['name' => ['This workspace already keeps a rule by that name.']]);
        }

        $operator = (string) ($attributes['match_operator'] ?? $rule?->match_operator ?? AssignmentRule::OPERATOR_ANY);

        if (! in_array($operator, AssignmentRule::OPERATORS, true)) {
            throw ValidationException::withMessages(['match_operator' => ['A rule matches on a value, a different value, nothing at all, or anything.']]);
        }

        $field = $this->field(
            $workspace,
            $subject,
            array_key_exists('match_field', $attributes) ? $attributes['match_field'] : $rule?->match_field,
            $operator,
        );

        // A value the form cleared arrives as null, which is not the same thing as
        // a request that never spoke of one: loosening a rule to "any lead" has to
        // let go of the value it used to look for.
        $value = $this->text(
            array_key_exists('match_value', $attributes) ? $attributes['match_value'] : $rule?->match_value,
            160,
        );

        if ($operator !== AssignmentRule::OPERATOR_ANY && $operator !== AssignmentRule::OPERATOR_IS_EMPTY && $value === null) {
            throw ValidationException::withMessages(['match_value' => ['Say what the field has to say for the rule to apply.']]);
        }

        $strategy = (string) ($attributes['strategy'] ?? $rule?->strategy ?? AssignmentRule::STRATEGY_ROUND_ROBIN);

        if (! in_array($strategy, AssignmentRule::STRATEGIES, true)) {
            throw ValidationException::withMessages(['strategy' => ['Share them by taking turns, or by giving one to whoever is holding the least.']]);
        }

        $pool = $this->pool($workspace, $attributes['member_ids'] ?? $rule?->member_ids ?? []);

        // A ceiling is asked for rather than looked for, so sending null on an
        // update means the rule stops capping — which is not the same as the
        // update leaving the subject out.
        $maxOpen = array_key_exists('max_open', $attributes)
            ? $attributes['max_open']
            : $rule?->max_open;
        $maxOpen = $maxOpen === null || $maxOpen === '' ? null : (int) $maxOpen;

        if ($maxOpen !== null && ($maxOpen < 1 || $maxOpen > 5000)) {
            throw ValidationException::withMessages(['max_open' => ['A ceiling is between one record and five thousand.']]);
        }

        $fields = [
            'subject' => $subject,
            'name' => $name,
            'match_field' => $field,
            'match_operator' => $operator,
            'match_value' => $value,
            'member_ids' => $pool,
            'strategy' => $strategy,
            'max_open' => $maxOpen,
            'is_active' => array_key_exists('is_active', $attributes)
                ? (bool) $attributes['is_active']
                : (bool) ($rule?->is_active ?? true),
            'position' => (int) ($attributes['position'] ?? $rule?->position ?? $this->nextPosition($workspace, $subject)),
        ];

        if ($rule === null) {
            $fields['workspace_id'] = $workspace->id;

            if (AssignmentRule::query()->where('workspace_id', $workspace->id)->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['name' => ['Forty rules between them is plenty for one workspace.']]);
            }

            return AssignmentRule::query()->create($fields);
        }

        $rule->fill($fields)->save();

        return $rule->fresh();
    }

    public function remove(AssignmentRule $rule): void
    {
        $rule->delete();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, AssignmentRule>
     */
    public function reorder(SuiteWorkspace $workspace, string $subject, array $ids): Collection
    {
        BusinessSchema::transaction(function () use ($workspace, $subject, $ids): void {
            foreach (array_values($ids) as $position => $id) {
                AssignmentRule::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('subject', $subject)
                    ->whereKey((int) $id)
                    ->update(['position' => $position, 'updated_at' => now()]);
            }
        });

        return $this->catalogue($workspace, $subject);
    }

    /**
     * Who this record should go to, and nobody if no rule has an opinion.
     *
     * @param  array<string, mixed>  $facts
     * @return array{member_id: int, rule_id: int}|null
     */
    public function pick(SuiteWorkspace $workspace, string $subject, array $facts): ?array
    {
        $rules = AssignmentRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject', $subject)
            ->active()
            ->orderBy('position')
            ->orderBy('id')
            ->limit(20)
            ->get();

        foreach ($rules as $rule) {
            if (! $rule->matches($facts)) {
                continue;
            }

            for ($attempt = 0; $attempt < 3; $attempt++) {
                $cursor = (int) $rule->cursor;
                $memberId = $this->choose($workspace, $rule);

                if ($memberId === null) {
                    break;
                }

                // The turn is taken and moved on in one statement, so two leads
                // captured in the same second cannot both read cursor 7 and both
                // land on the same seat. A lost update here is a colleague who
                // quietly takes twice the queue.
                $moved = AssignmentRule::query()
                    ->whereKey($rule->id)
                    ->where('cursor', $cursor)
                    ->update([
                        'cursor' => ($cursor + 1) % self::CURSPAN,
                        'assigned_count' => DB::raw('assigned_count + 1'),
                        'last_assigned_at' => now(),
                        'updated_at' => now(),
                    ]) === 1;

                if ($moved) {
                    return ['member_id' => $memberId, 'rule_id' => (int) $rule->id];
                }

                $rule = AssignmentRule::query()->whereKey($rule->id)->find();

                if ($rule === null) {
                    break;
                }
            }
        }

        return null;
    }

    /**
     * Hand out everything nobody owns yet, oldest first.
     *
     * @return array{assigned: int, skipped: int, rules: list<int>}
     */
    public function balance(SuiteWorkspace $workspace, string $subject, ?SuiteMember $actor = null): array
    {
        $model = SuiteSubjects::model($subject);
        $owned = 0;
        $skipped = 0;
        $rules = [];

        $rows = $model::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('owner_member_id')
            ->when($subject === AssignmentRule::SUBJECT_LEAD,
                fn ($query) => $query->whereIn('status', Lead::WORKABLE_STATUSES)->orderBy('id'))
            ->when($subject === AssignmentRule::SUBJECT_DEAL,
                fn ($query) => $query->where('status', Deal::STATUS_OPEN)->orderBy('id'))
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $picked = $this->pick($workspace, $subject, SuiteSubjects::facts($row, $workspace, $subject));

            if ($picked === null) {
                $skipped++;

                continue;
            }

            // Taken only while it is still unowned, so a record somebody claimed
            // between the read above and this write keeps the owner they were
            // given instead of being overwritten by this batch. The turn the
            // rule already spent on it is not handed back.
            $claimed = $model::query()
                ->whereKey($row->getKey())
                ->whereNull('owner_member_id')
                ->update(['owner_member_id' => $picked['member_id'], 'updated_at' => now()]) === 1;

            if (! $claimed) {
                $skipped++;

                continue;
            }

            $owned++;
            $rules[] = (int) $picked['rule_id'];
        }

        return [
            'assigned' => $owned,
            'skipped' => $skipped,
            'rules' => array_values(array_unique($rules)),
        ];
    }

    /**
     * How much of this kind each seat is holding right now, keyed by seat id.
     *
     * One grouped query rather than one count per seat: a rule with a pool of
     * ten seats and a batch of two hundred leads was asking two thousand
     * questions before it handed out the first record.
     *
     * @param  list<int>|null  $memberIds
     * @return array<int, int>
     */
    public function tally(SuiteWorkspace $workspace, string $subject, ?array $memberIds = null): array
    {
        $rows = $subject === AssignmentRule::SUBJECT_DEAL
            ? Deal::query()
                ->where('workspace_id', $workspace->id)
                ->where('status', Deal::STATUS_OPEN)
            : Lead::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', Lead::WORKABLE_STATUSES);

        if ($memberIds !== null) {
            if ($memberIds === []) {
                return [];
            }

            $rows->whereIn('owner_member_id', $memberIds);
        }

        $rows->whereNotNull('owner_member_id')
            ->selectRaw('owner_member_id, count(*) as aggregate')
            ->groupBy('owner_member_id');

        $out = [];

        foreach ($rows->get() as $row) {
            $out[(int) $row->owner_member_id] = (int) $row->aggregate;
        }

        return $out;
    }

    /**
     * The seat this rule hands the next record to, or null when its pool is empty
     * right now — which is an answer, not a failure: the record simply stays where
     * the merchant left it.
     */
    private function choose(SuiteWorkspace $workspace, AssignmentRule $rule): ?int
    {
        $pool = array_values(array_filter(array_map(
            static fn ($id): int => (int) $id,
            (array) $rule->member_ids,
        ), static fn (int $id): bool => $id > 0));

        if ($pool === []) {
            return null;
        }

        $seats = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $pool)
            ->where('status', SuiteMember::STATUS_ACTIVE)
            ->where('role', '!=', SuiteMember::ROLE_VIEWER)
            ->get()
            ->keyBy('id');

        $held = $this->tally($workspace, (string) $rule->subject, $pool);

        $ceiling = (int) $rule->max_open;

        $waiting = array_values(array_filter(
            $pool,
            fn (int $id): bool => $seats->has($id) && ($ceiling <= 0 || ($held[$id] ?? 0) < $ceiling),
        ));

        if ($waiting === []) {
            return null;
        }

        if ($rule->strategy === AssignmentRule::STRATEGY_LEAST_LOADED) {
            usort($waiting, fn (int $a, int $b): int => [$held[$a] ?? 0, $a] <=> [$held[$b] ?? 0, $b]);

            return $waiting[0];
        }

        return $waiting[((int) $rule->cursor) % count($waiting)];
    }

    /**
     * @return list<int>
     */
    private function pool(SuiteWorkspace $workspace, mixed $given): array
    {
        $ids = [];

        foreach ((array) ($given ?: []) as $id) {
            $id = (int) $id;

            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            throw ValidationException::withMessages(['member_ids' => ['A rule has to name at least one person to hand records to.']]);
        }

        if (count($ids) > AssignmentRule::MAX_POOL) {
            throw ValidationException::withMessages(['member_ids' => ['A pool takes '.AssignmentRule::MAX_POOL.' seats at most.']]);
        }

        $missing = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();

        $foreign = array_values(array_diff($ids, array_map('intval', $missing)));

        if ($foreign !== []) {
            throw ValidationException::withMessages([
                'member_ids' => ['Seat '.implode(', ', $foreign).' is not a seat in this workspace.'],
            ]);
        }

        return $ids;
    }

    /**
     * The field a rule reads has to be a column of the record it watches.
     */
    private function field(SuiteWorkspace $workspace, string $subject, mixed $given, string $operator): ?string
    {
        $field = $this->text($given, 40);

        if ($operator === AssignmentRule::OPERATOR_ANY) {
            return $field;
        }

        if ($field === null) {
            throw ValidationException::withMessages(['match_field' => ['Say which field the rule looks at.']]);
        }

        $columns = SuiteSubjects::columns($subject);

        if (! in_array($field, $columns, true)) {
            throw ValidationException::withMessages(['match_field' => ['A rule cannot read a '.strtolower(SuiteSubjects::label($subject)).' by '.$field.'.']]);
        }

        return $field;
    }

    private function nextPosition(SuiteWorkspace $workspace, string $subject): int
    {
        return (int) AssignmentRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject', $subject)
            ->max('position') + 1;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
