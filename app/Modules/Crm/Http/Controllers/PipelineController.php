<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Crm\Services\PipelineService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How a workspace sells, written down: the routes deals travel and the steps on
 * them. This is configuration, so it asks for a manager rather than an agent.
 */
class PipelineController extends CrmController
{
    public function __construct(private readonly PipelineService $pipelines) {}

    public function index(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json([
            'data' => $this->pipelines->all($workspace)
                ->map(static fn (Pipeline $pipeline): array => CrmPayload::pipeline($pipeline))
                ->values()
                ->all(),
        ]);
    }

    public function show(SuiteContext $context, int $pipeline): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Pipeline::class, $pipeline, 'No such pipeline in this workspace.');

        return response()->json([
            'pipeline' => CrmPayload::pipeline($row->load('stages')),
            'deals' => $row->deals()
                ->with('stage')
                ->open()
                ->orderBy('stage_id')
                ->get()
                ->map(static fn ($deal): array => [
                    'id' => (int) $deal->id,
                    'name' => $deal->name,
                    'amount' => (int) $deal->amount,
                    'stage' => CrmPayload::stage($deal->stage),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'stages' => ['nullable', 'array', 'max:20'],
            'stages.*' => ['string', 'min:1', 'max:80'],
        ]);

        $stages = isset($validated['stages']) ? array_values((array) $validated['stages']) : null;

        return response()->json([
            'pipeline' => CrmPayload::pipeline($this->pipelines->add($workspace, $validated, $stages)),
        ], 201);
    }

    public function update(Request $request, SuiteContext $context, int $pipeline): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Pipeline::class, $pipeline, 'No such pipeline in this workspace.');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
        ]);

        return response()->json([
            'pipeline' => CrmPayload::pipeline($this->pipelines->rename($workspace, $row, $validated)),
        ]);
    }

    public function destroy(SuiteContext $context, int $pipeline): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Pipeline::class, $pipeline, 'No such pipeline in this workspace.');
        $this->pipelines->remove($workspace, $row);

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function storeStage(Request $request, SuiteContext $context, int $pipeline): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Pipeline::class, $pipeline, 'No such pipeline in this workspace.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'probability' => ['nullable', 'integer', 'between:0,100'],
            'after_stage_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'stage' => CrmPayload::stage($this->pipelines->addStage($row, $validated)),
            'pipeline' => CrmPayload::pipeline($row->load('stages')),
        ], 201);
    }

    public function updateStage(Request $request, SuiteContext $context, int $stage): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->findStage($context, $stage);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:80'],
            'probability' => ['sometimes', 'integer', 'between:0,100'],
        ]);

        return response()->json(['stage' => CrmPayload::stage($this->pipelines->updateStage($row, $validated))]);
    }

    public function destroyStage(SuiteContext $context, int $stage): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->findStage($context, $stage);
        $this->pipelines->removeStage($row);

        return response()->json(['removed' => (int) $row->id]);
    }

    public function reorder(Request $request, SuiteContext $context, int $pipeline): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, Pipeline::class, $pipeline, 'No such pipeline in this workspace.');

        $validated = $request->validate([
            'stages' => ['required', 'array', 'min:1'],
            'stages.*' => ['integer'],
        ]);

        return response()->json([
            'pipeline' => CrmPayload::pipeline(
                $this->pipelines->reorder($row, array_map('intval', (array) $validated['stages']))
            ),
        ]);
    }

    /**
     * Stages hang off a pipeline, so the workspace is reached through the pipeline
     * that owns the stage rather than a column the stage does not have.
     */
    private function findStage(SuiteContext $context, int $id): Stage
    {
        $stage = Stage::query()
            ->whereHas('pipeline', fn ($query) => $query->where('workspace_id', $context->id()))
            ->whereKey($id)
            ->first();

        abort_if($stage === null, 404, 'No such stage in this workspace.');

        return $stage;
    }
}
