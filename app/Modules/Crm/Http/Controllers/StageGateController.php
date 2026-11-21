<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Crm\Models\StageGate;
use App\Modules\Crm\Services\StageGateService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a stage demands before a deal is allowed to stand in it.
 *
 * This is the part of a sales process that is not a report: a manager who has
 * watched deals marked won with no amount on them, or skipped from "New" straight
 * to "Negotiation" with nobody ever called, says so once here instead of in a
 * hundred hallway conversations. The deal form reads the gate back, so a seller
 * sees what is missing before they are refused rather than after.
 *
 * Arranging gates is manager work; reading them is everybody's, because the whole
 * value of a gate is that the person in front of it knows it is there.
 */
class StageGateController extends CrmController
{
    public function __construct(private readonly StageGateService $gates) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $pipelines = Pipeline::query()
            ->with(['stages' => fn ($query) => $query->orderBy('position')])
            ->where('workspace_id', $workspace->id)
            ->orderBy('is_default', 'desc')
            ->orderBy('id')
            ->get();

        $wanted = $request->input('pipeline_id');
        $only = $wanted === null || $wanted === '' ? null : $pipelines->firstWhere('id', (int) $wanted);

        abort_if($wanted !== null && $wanted !== '' && $only === null, 404, 'No such pipeline in this workspace.');

        return response()->json([
            'gates' => $this->rows($workspace, $this->gates->catalogue($workspace, $only)),
            'pipelines' => $pipelines->map(static fn (Pipeline $pipeline): array => CrmPayload::pipeline($pipeline))->values()->all(),
            'fields' => StageGate::FIELDS,
            'roles' => SuiteMember::ROLES,
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'deals.gates.manage', SuiteAccess::ACTION_MANAGE);

        return response()->json(
            ['gate' => $this->present($workspace, $this->gates->save($workspace, $this->attributes($request)))],
            201,
        );
    }

    public function update(Request $request, SuiteContext $context, int $gate): JsonResponse
    {
        $workspace = $this->allow($context, 'deals.gates.manage', SuiteAccess::ACTION_MANAGE);

        $row = $this->gates->save(
            $workspace,
            $this->attributes($request),
            $this->find($context, StageGate::class, $gate, 'No such gate in this workspace.'),
        );

        return response()->json(['gate' => $this->present($workspace, $row)]);
    }

    public function destroy(SuiteContext $context, int $gate): JsonResponse
    {
        $this->allow($context, 'deals.gates.manage', SuiteAccess::ACTION_MANAGE);
        $this->gates->remove($this->find($context, StageGate::class, $gate, 'No such gate in this workspace.'));

        return response()->json(['removed' => $gate]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request): array
    {
        return $request->validate([
            'pipeline_id' => ['required', 'integer'],
            'stage_id' => ['required', 'integer'],
            'required_fields' => ['nullable', 'array', 'max:'.count(StageGate::FIELDS)],
            'required_fields.*' => ['string', 'max:40'],
            'min_amount' => ['nullable', 'integer', 'between:0,100000000000'],
            'allowed_roles' => ['nullable', 'array', 'max:'.count(SuiteMember::ROLES)],
            'allowed_roles.*' => ['string', 'max:20'],
            'allowed_from' => ['nullable', 'array', 'max:40'],
            'allowed_from.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(SuiteWorkspace $workspace, iterable $gates): array
    {
        $out = [];

        foreach ($gates as $gate) {
            $out[] = $this->present($workspace, $gate);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SuiteWorkspace $workspace, StageGate $gate): array
    {
        $stage = $gate->relationLoaded('stage') ? $gate->stage : Stage::query()->find($gate->stage_id);
        $from = array_map('intval', (array) $gate->allowed_from);

        return [
            'id' => (int) $gate->id,
            'pipeline_id' => (int) $gate->pipeline_id,
            'stage_id' => (int) $gate->stage_id,
            'stage' => CrmPayload::stage($stage),
            'required_fields' => array_values(array_map('strval', (array) $gate->required_fields)),
            'required_labels' => array_values(array_map(
                static fn (string $field): string => StageGate::FIELDS[$field] ?? $field,
                array_map('strval', (array) $gate->required_fields),
            )),
            'min_amount' => (int) $gate->min_amount,
            'currency' => $workspace->currencyCode(),
            'allowed_roles' => array_values(array_map('strval', (array) $gate->allowed_roles)),
            'allowed_from' => $from,
            'allowed_from_names' => $from === [] ? [] : Stage::query()
                ->whereIn('id', $from)
                ->orderBy('position')
                ->pluck('name')
                ->all(),
            'note' => $gate->note,
            'updated_at' => $gate->updated_at?->toIso8601String(),
        ];
    }
}
