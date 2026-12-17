<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Building the route a deal travels.
 *
 * Every workspace gets one pipeline the moment CRM is used, because a deal must
 * sit on a stage and a stage must sit on a pipeline. The rest — a second route for
 * a second way of selling, a renamed step, the odds a stage really means — belongs
 * to the merchant, not to the platform.
 */
class PipelineService
{
    /**
     * Above any route a merchant can write, so a stage can be moved aside while
     * the rest of its pipeline is renumbered.
     */
    private const PARKED = 10_000;

    /**
     * The default route: [name, probability, won, lost].
     *
     * @var list<array{0: string, 1: int, 2: bool, 3: bool}>
     */
    public const TEMPLATE = [
        ['Qualification', 10, false, false],
        ['Needs analysis', 30, false, false],
        ['Proposal', 55, false, false],
        ['Negotiation', 80, false, false],
        ['Won', 100, true, false],
        ['Lost', 0, false, true],
    ];

    /**
     * The workspace's default pipeline, created the first time anything needs one.
     */
    public function ensure(SuiteWorkspace $workspace): Pipeline
    {
        $existing = Pipeline::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing->load('stages');
        }

        $pipeline = Pipeline::query()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Sales pipeline',
            'description' => 'The default route from a first conversation to a closed deal.',
            'is_default' => true,
        ]);

        foreach (self::TEMPLATE as $index => [$name, $probability, $won, $lost]) {
            Stage::query()->create([
                'pipeline_id' => $pipeline->id,
                'name' => $name,
                'position' => $index + 1,
                'probability' => $probability,
                'is_won' => $won,
                'is_lost' => $lost,
            ]);
        }

        return $pipeline->load('stages');
    }

    /**
     * @return Collection<int, Pipeline>
     */
    public function all(SuiteWorkspace $workspace): Collection
    {
        $this->ensure($workspace);

        return Pipeline::query()
            ->with('stages')
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    /**
     * A second route, for a business that sells two ways.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $stages
     */
    public function add(SuiteWorkspace $workspace, array $attributes, ?array $stages = null): Pipeline
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['Give the pipeline a name of up to 80 characters.']]);
        }

        if (Pipeline::query()->where('workspace_id', $workspace->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => ['A pipeline called '.$name.' already exists.']]);
        }

        $template = $stages === null || $stages === []
            ? self::TEMPLATE
            : array_map(
                static fn (string $stageName): array => [trim($stageName), 50, false, false],
                array_values($stages),
            );

        // A route keyed by hand still has to be able to end, or a deal never closes.
        $hasExit = collect($template)->contains(static fn (array $row): bool => $row[2] || $row[3]);

        $pipeline = BusinessSchema::transaction(function () use ($workspace, $name, $attributes, $template, $hasExit): Pipeline {
            $created = Pipeline::query()->create([
                'workspace_id' => $workspace->id,
                'name' => $name,
                'description' => $this->text($attributes['description'] ?? null, 300),
                'is_default' => false,
            ]);

            $position = 0;

            foreach ($template as [$stageName, $probability, $won, $lost]) {
                Stage::query()->create([
                    'pipeline_id' => $created->id,
                    'name' => mb_substr($stageName, 0, 80),
                    'position' => ++$position,
                    'probability' => $probability,
                    'is_won' => $won,
                    'is_lost' => $lost,
                ]);
            }

            if (! $hasExit) {
                Stage::query()->create([
                    'pipeline_id' => $created->id,
                    'name' => 'Won',
                    'position' => ++$position,
                    'probability' => 100,
                    'is_won' => true,
                ]);

                Stage::query()->create([
                    'pipeline_id' => $created->id,
                    'name' => 'Lost',
                    'position' => ++$position,
                    'probability' => 0,
                    'is_lost' => true,
                ]);
            }

            return $created;
        });

        return $pipeline->load('stages');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function rename(SuiteWorkspace $workspace, Pipeline $pipeline, array $attributes): Pipeline
    {
        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);
            $clash = Pipeline::query()
                ->where('workspace_id', $workspace->id)
                ->where('name', $name)
                ->whereKeyNot($pipeline->id)
                ->exists();

            if ($name === '' || $clash) {
                throw ValidationException::withMessages(['name' => ['Another pipeline already uses that name.']]);
            }

            $pipeline->name = mb_substr($name, 0, 80);
        }

        if (array_key_exists('description', $attributes)) {
            $pipeline->description = $this->text($attributes['description'], 300);
        }

        $pipeline->save();

        return $pipeline->fresh()->load('stages');
    }

    /**
     * Retire a route. Deals keep their history, so a pipeline goes only while
     * nothing is walking it, and the workspace is never left without one.
     */
    public function remove(SuiteWorkspace $workspace, Pipeline $pipeline): void
    {
        if (Deal::query()->where('pipeline_id', $pipeline->id)->exists()) {
            throw ValidationException::withMessages([
                'pipeline' => ['This pipeline still has deals. Move them first, then remove it.'],
            ]);
        }

        if (Pipeline::query()->where('workspace_id', $workspace->id)->count() <= 1) {
            throw ValidationException::withMessages([
                'pipeline' => ['A workspace always keeps one pipeline.'],
            ]);
        }

        BusinessSchema::transaction(function () use ($workspace, $pipeline): void {
            $wasDefault = (bool) $pipeline->is_default;
            $pipeline->delete();

            if ($wasDefault) {
                $next = Pipeline::query()->where('workspace_id', $workspace->id)->orderBy('id')->first();
                $next?->forceFill(['is_default' => true])->save();
            }
        });
    }

    /**
     * Drop a step into the route, ahead of the exits so a deal can still be won.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function addStage(Pipeline $pipeline, array $attributes): Stage
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['Give the stage a name of up to 80 characters.']]);
        }

        if ($pipeline->stages()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => ['That pipeline already has a stage called '.$name.'.']]);
        }

        $probability = max(0, min(100, (int) ($attributes['probability'] ?? 50)));
        $after = (int) ($attributes['after_stage_id'] ?? 0);

        if ($after > 0 && $pipeline->stages()->whereKey($after)->doesntExist()) {
            throw ValidationException::withMessages([
                'after_stage_id' => ['No such stage in that pipeline to place this one after.'],
            ]);
        }

        return BusinessSchema::transaction(function () use ($pipeline, $name, $probability, $after): Stage {
            $exit = $pipeline->stages()->where('is_won', false)->where('is_lost', false)->count() + 1;

            $position = $after > 0
                ? (int) Stage::query()->whereKey($after)->value('position') + 1
                : min($exit, $pipeline->stages()->count() + 1);

            $shifted = $pipeline->stages()
                ->where('position', '>=', $position)
                ->get()
                ->mapWithKeys(static fn (Stage $stage): array => [(int) $stage->id => (int) $stage->position + 1])
                ->all();

            $this->place($pipeline, $shifted);

            return Stage::query()->create([
                'pipeline_id' => $pipeline->id,
                'name' => mb_substr($name, 0, 80),
                'position' => $position,
                'probability' => $probability,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateStage(Stage $stage, array $attributes): Stage
    {
        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);

            if ($name === '') {
                throw ValidationException::withMessages(['name' => ['A stage needs a name.']]);
            }

            $stage->name = mb_substr($name, 0, 80);
        }

        if (array_key_exists('probability', $attributes)) {
            if ($stage->is_won || $stage->is_lost) {
                throw ValidationException::withMessages(['probability' => ['An exit stage always means 100 or nothing.']]);
            }

            $probability = (int) $attributes['probability'];

            if ($probability < 0 || $probability > 100) {
                throw ValidationException::withMessages(['probability' => ['The odds are a whole percent between 0 and 100.']]);
            }

            $stage->probability = $probability;
        }

        $stage->save();

        return $stage->fresh();
    }

    /**
     * Take a step out of the route. Any deal standing on it moves to the step
     * below, so deleting a stage never loses a deal.
     */
    public function removeStage(Stage $stage): void
    {
        $pipeline = $stage->pipeline;
        $working = $pipeline->stages()->where('is_won', false)->where('is_lost', false)->count();

        if (! $stage->isExit() && $working <= 1) {
            throw ValidationException::withMessages(['stage' => ['A pipeline needs a working stage left.']]);
        }

        if ($stage->is_won && $pipeline->stages()->where('is_won', true)->count() === 1) {
            throw ValidationException::withMessages(['stage' => ['A pipeline must keep a stage that means the deal was won.']]);
        }

        if ($stage->is_lost && $pipeline->stages()->where('is_lost', true)->count() === 1) {
            throw ValidationException::withMessages(['stage' => ['A pipeline must keep a stage that means the deal was lost.']]);
        }

        BusinessSchema::transaction(function () use ($stage, $pipeline): void {
            $next = Deal::query()->where('stage_id', $stage->id)->exists() ? $this->fallbackStage($pipeline, $stage) : null;

            if ($next !== null) {
                Deal::query()->where('stage_id', $stage->id)->update([
                    'stage_id' => $next->id,
                    'probability' => $next->probability,
                ]);
            }

            $stage->delete();
            $this->resequence($pipeline);
        });
    }

    /**
     * Put the steps in the order the merchant means.
     *
     * @param  list<int>  $stageIds
     */
    public function reorder(Pipeline $pipeline, array $stageIds): Pipeline
    {
        $stages = $pipeline->stages()->get()->keyBy('id');
        $ids = array_map(static fn ($id): int => (int) $id, array_values($stageIds));

        if (count($ids) !== $stages->count() || $stages->keys()->diff($ids)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'stages' => ['List every stage of this pipeline, once each, in the order you want.'],
            ]);
        }

        $working = 0;
        $positions = [];

        foreach ($ids as $index => $id) {
            $stage = $stages[$id];

            if ($stage->isExit() && $working === 0) {
                throw ValidationException::withMessages(['stages' => ['A deal has to sit on a working stage before the route ends.']]);
            }

            if (! $stage->isExit()) {
                $working++;
            }

            $positions[$id] = $index + 1;
        }

        BusinessSchema::transaction(function () use ($pipeline, $positions): void {
            $this->place($pipeline, $positions);
        });

        return $pipeline->fresh()->load('stages');
    }

    /**
     * Where a new deal starts: the first stage that is not an exit.
     */
    public function firstStage(Pipeline $pipeline): Stage
    {
        $stage = $pipeline->stages()
            ->where('is_won', false)
            ->where('is_lost', false)
            ->orderBy('position')
            ->first();

        if ($stage === null) {
            throw ValidationException::withMessages(['pipeline' => ['That pipeline has no working stage.']]);
        }

        return $stage;
    }

    /**
     * A stage of this pipeline, or nothing.
     */
    public function stage(Pipeline $pipeline, int $stageId): Stage
    {
        $stage = Stage::query()->where('pipeline_id', $pipeline->id)->whereKey($stageId)->first();

        if ($stage === null) {
            throw ValidationException::withMessages(['stage_id' => ['No such stage in that pipeline.']]);
        }

        return $stage;
    }

    private function fallbackStage(Pipeline $pipeline, Stage $removed): ?Stage
    {
        // The stages relation already orders by position, so the fallback is
        // written on the base query to control the direction of the sort.
        $below = Stage::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('position', '<', $removed->position)
            ->orderByDesc('position')
            ->first();

        return $below ?? Stage::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('position', '>', $removed->position)
            ->orderBy('position')
            ->first();
    }

    private function resequence(Pipeline $pipeline): void
    {
        $positions = [];

        foreach ($pipeline->stages()->orderBy('position')->get() as $index => $stage) {
            $positions[(int) $stage->id] = $index + 1;
        }

        $this->place($pipeline, $positions);
    }

    /**
     * Write positions without stepping over a position another stage holds.
     *
     * Position is unique inside a pipeline, so a stage cannot move into a slot
     * that is still occupied: the affected steps are parked above the route and
     * dropped into place afterwards. Both passes happen in the caller's
     * transaction, so nobody reads a pipeline half-moved.
     *
     * @param  array<int, int>  $positions  stage id => wanted position
     */
    private function place(Pipeline $pipeline, array $positions): void
    {
        if ($positions === []) {
            return;
        }

        $stages = $pipeline->stages()->whereIn('id', array_keys($positions))->get()->keyBy('id');

        foreach ($positions as $id => $position) {
            $stages[$id]->forceFill(['position' => self::PARKED + $position])->save();
        }

        foreach ($positions as $id => $position) {
            $stages[$id]->forceFill(['position' => $position])->save();
        }
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
