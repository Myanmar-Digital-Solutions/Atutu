<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Crm\Models\StageGate;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The stages a pipeline insists on, and what crossing into one costs.
 *
 * A gate is read at the moment a deal tries to enter, against the deal as the
 * person filling the form says it will be — so a seller who types the amount and
 * the close date into the move itself walks straight through, and one who tries
 * to mark a blank deal won does not. That is the difference between a rule that
 * teaches a habit and a rule that only punishes a click.
 *
 * Gates are per stage, one each. Two gates on one stage would be a contradiction
 * waiting to happen, and a manager who wants a stricter second opinion writes a
 * stage, not a second gate.
 */
class StageGateService
{
    /**
     * @return Collection<int, StageGate>
     */
    public function catalogue(SuiteWorkspace $workspace, ?Pipeline $pipeline = null): Collection
    {
        return StageGate::query()
            ->with('stage')
            ->where('workspace_id', $workspace->id)
            ->when($pipeline !== null, fn ($query) => $query->where('pipeline_id', $pipeline->id))
            ->orderBy('pipeline_id')
            ->orderBy('stage_id')
            ->get();
    }

    public function forStage(Stage $stage): ?StageGate
    {
        return StageGate::query()
            ->where('workspace_id', $stage->pipeline?->workspace_id ?? 0)
            ->where('stage_id', $stage->id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?StageGate $gate = null): StageGate
    {
        $pipeline = $this->pipeline($workspace, $this->given($attributes, 'pipeline_id', $gate?->pipeline_id));
        $stage = $this->stage($pipeline, (int) $this->given($attributes, 'stage_id', $gate?->stage_id ?? 0));

        if ($gate !== null && $gate->stage_id === $stage->id && (int) $gate->pipeline_id === (int) $pipeline->id) {
            // Same row, fine.
        } elseif (StageGate::query()->where('pipeline_id', $pipeline->id)->where('stage_id', $stage->id)->exists()) {
            throw ValidationException::withMessages(['stage_id' => ['That stage already has a gate. Change it instead of writing a second one.']]);
        }

        $required = $this->required($this->given($attributes, 'required_fields', $gate?->required_fields ?? []));
        $roles = $this->roles($this->given($attributes, 'allowed_roles', $gate?->allowed_roles ?? []));
        $from = $this->from($pipeline, $stage, $this->given($attributes, 'allowed_from', $gate?->allowed_from ?? []));
        $min = (int) ($this->given($attributes, 'min_amount', $gate?->min_amount ?? 0) ?? 0);

        if ($min < 0 || $min > 100000000000) {
            throw ValidationException::withMessages(['min_amount' => ['A floor has to be a number a deal could actually reach.']]);
        }

        $fields = [
            'pipeline_id' => (int) $pipeline->id,
            'stage_id' => (int) $stage->id,
            'required_fields' => $required,
            'min_amount' => $min,
            'allowed_roles' => $roles,
            'allowed_from' => $from,
            'note' => $this->text($this->given($attributes, 'note', $gate?->note), 300),
        ];

        if ($fields['required_fields'] === [] && $fields['min_amount'] === 0
            && $fields['allowed_roles'] === [] && $fields['allowed_from'] === []) {
            throw ValidationException::withMessages(['required_fields' => ['A gate that asks nothing is not a gate — remove it instead.']]);
        }

        if ($gate === null) {
            $fields['workspace_id'] = $workspace->id;

            return StageGate::query()->create($fields);
        }

        $gate->fill($fields)->save();

        return $gate->fresh();
    }

    public function remove(StageGate $gate): void
    {
        $gate->delete();
    }

    /**
     * A change says what it changes, and a field the form cleared says that too.
     * An empty floor is not the same as a request that never mentioned one, so the
     * keys are looked for rather than read for their truthiness.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function given(array $attributes, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $attributes) ? $attributes[$key] : $fallback;
    }

    /**
     * Stop the move, or say nothing.
     *
     * @param  array<string, mixed>  $proposed  what the person moving the deal says it will hold
     */
    public function assert(
        SuiteWorkspace $workspace,
        Deal $deal,
        Stage $stage,
        ?SuiteMember $actor,
        array $proposed = [],
    ): void {
        $gate = $this->forStage($stage);

        if ($gate === null || $gate->isQuiet()) {
            return;
        }

        $this->assertTransition($gate, $deal, $stage);
        $this->assertRole($gate, $actor, $stage);
        $this->assertFields($gate, $deal, $stage, $proposed);
    }

    private function assertTransition(StageGate $gate, Deal $deal, Stage $stage): void
    {
        $from = array_map('intval', (array) $gate->allowed_from);

        if ($from === [] || in_array((int) $deal->stage_id, $from, true)) {
            return;
        }

        $names = Stage::query()
            ->whereIn('id', $from)
            ->orderBy('position')
            ->pluck('name')
            ->all();

        throw ValidationException::withMessages([
            'stage_id' => [sprintf(
                '%s is only reached from %s — a deal cannot skip here from %s.',
                $stage->name,
                implode(' or ', $names) ?: 'a stage that no longer exists',
                (string) $deal->stage?->name ?? 'where it is',
            )],
        ]);
    }

    private function assertRole(StageGate $gate, ?SuiteMember $actor, Stage $stage): void
    {
        $roles = array_map('strval', (array) $gate->allowed_roles);

        // A move nobody performed by hand — a conversion, an import, a rule — has
        // no role to check, and blocking it would silently break the feature that
        // made it. A person always has a seat, and a seat always has a role.
        if ($roles === [] || $actor === null) {
            return;
        }

        if (in_array((string) $actor->role, $roles, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'stage_id' => [sprintf(
                'Only a %s may move a deal into %s — your seat is %s.',
                implode(' or ', $roles),
                $stage->name,
                $actor->role,
            )],
        ]);
    }

    /**
     * @param  array<string, mixed>  $proposed
     */
    private function assertFields(StageGate $gate, Deal $deal, Stage $stage, array $proposed): void
    {
        $errors = [];
        $ceiling = (int) $gate->min_amount;

        foreach ((array) $gate->required_fields as $field) {
            $field = (string) $field;
            $value = array_key_exists($field, $proposed) ? $proposed[$field] : $deal->getAttribute($field);

            if ($this->answered($field, $value)) {
                continue;
            }

            $errors[$field] = [sprintf(
                '%s needs %s before a deal can stand there.',
                $stage->name,
                StageGate::FIELDS[$field] ?? $field,
            )];
        }

        if ($ceiling > 0) {
            $amount = (int) (array_key_exists('amount', $proposed) ? $proposed['amount'] : $deal->amount);

            if ($amount < $ceiling) {
                $errors['amount'] = [sprintf('%s only takes a deal worth at least %s.', $stage->name, number_format($ceiling))];
            }
        }

        if ($errors !== []) {
            if ($gate->note !== null && $gate->note !== '') {
                $errors += ['stage' => [$gate->note]];
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * A probability of zero is an answer; an empty string or a null is not.
     *
     * @param  array<string, mixed>|string|int|float|null  $value
     */
    private function answered(string $field, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_array($value)) {
            return $value !== [];
        }

        if ($field === 'amount') {
            return (int) $value > 0;
        }

        return trim((string) $value) !== '';
    }

    /**
     * @return list<string>
     */
    private function required(mixed $given): array
    {
        $fields = [];

        foreach ((array) ($given ?: []) as $field) {
            $field = trim((string) $field);

            if ($field === '') {
                continue;
            }

            if (! array_key_exists($field, StageGate::FIELDS)) {
                throw ValidationException::withMessages([
                    'required_fields' => ['A gate may ask for '.implode(', ', array_keys(StageGate::FIELDS)).'.'],
                ]);
            }

            if (! in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function roles(mixed $given): array
    {
        $roles = [];

        foreach ((array) ($given ?: []) as $role) {
            $role = trim((string) $role);

            if ($role === '') {
                continue;
            }

            if (! in_array($role, SuiteMember::ROLES, true)) {
                throw ValidationException::withMessages(['allowed_roles' => ['That is not a workspace role.']]);
            }

            if (! in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * @return list<int>
     */
    private function from(Pipeline $pipeline, Stage $stage, mixed $given): array
    {
        $ids = [];

        foreach ((array) ($given ?: []) as $id) {
            $id = (int) $id;

            if ($id <= 0 || $id === (int) $stage->id || in_array($id, $ids, true)) {
                continue;
            }

            if (! Stage::query()->where('pipeline_id', $pipeline->id)->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['allowed_from' => ['A stage of another pipeline cannot lead into this one.']]);
            }

            $ids[] = $id;
        }

        return $ids;
    }

    private function pipeline(SuiteWorkspace $workspace, mixed $id): Pipeline
    {
        $pipeline = Pipeline::query()
            ->where('workspace_id', $workspace->id)
            ->find((int) $id);

        if ($pipeline === null) {
            throw ValidationException::withMessages(['pipeline_id' => ['No such pipeline in this workspace.']]);
        }

        return $pipeline;
    }

    private function stage(Pipeline $pipeline, int $id): Stage
    {
        if ($id <= 0) {
            throw ValidationException::withMessages(['stage_id' => ['Say which stage the gate stands in front of.']]);
        }

        $stage = Stage::query()->where('pipeline_id', $pipeline->id)->find($id);

        if ($stage === null) {
            throw ValidationException::withMessages(['stage_id' => ['That stage is not in that pipeline.']]);
        }

        return $stage;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
