<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Services\DealService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The board the sales team works: deals, the stage they sit on, and what closing
 * one costs or earns.
 */
class DealController extends CrmController
{
    public function __construct(
        private readonly DealService $deals,
        private readonly SavedViewService $views,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:open,won,lost,all'],
            'pipeline_id' => ['nullable', 'integer'],
            'stage_id' => ['nullable', 'integer'],
            'owner_member_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', 'integer'],
        ]);

        $view = $this->views->requested($workspace, $context->member(), SuiteSubjects::DEAL, $validated['view'] ?? null);

        $like = $this->like($validated['q'] ?? null);
        $status = $validated['status'] ?? 'open';

        $rows = $this->views->apply(Deal::query()
            ->with('stage', 'party', 'owner.user', 'document')
            ->where('workspace_id', $workspace->id)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when(
                ($validated['pipeline_id'] ?? null) !== null,
                fn ($query) => $query->where('pipeline_id', (int) $validated['pipeline_id'])
            )
            ->when(
                ($validated['stage_id'] ?? null) !== null,
                fn ($query) => $query->where('stage_id', (int) $validated['stage_id'])
            )
            ->when(
                ($validated['owner_member_id'] ?? null) !== null,
                fn ($query) => $query->where('owner_member_id', (int) $validated['owner_member_id'])
            )
            ->when($like !== null, fn ($query) => $query->where('name', 'like', $like)), $view)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Deal $deal): array => CrmPayload::deal($deal),
        ));
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $deal = $this->deals->save($workspace, $this->rules($request, true), null, $context->member());

        return response()->json(['deal' => CrmPayload::deal($deal)], 201);
    }

    public function show(SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');

        return response()->json([
            'deal' => CrmPayload::deal($row->load('stage', 'party', 'lead', 'owner.user', 'document', 'pipeline')),
            'activities' => $row->activities()
                ->with(['assignee.user', 'lead'])
                ->orderByRaw('due_at is null, due_at')
                ->limit(50)
                ->get()
                ->map(static fn ($activity): array => CrmPayload::activity($activity))
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');
        $updated = $this->deals->save($workspace, $this->rules($request, false), $row, $context->member());

        return response()->json(['deal' => CrmPayload::deal($updated)]);
    }

    /**
     * One endpoint for every drag on the board: a working stage moves, an exit
     * stage closes, and the service decides which conversation to have.
     */
    public function move(Request $request, SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');

        $validated = $request->validate([
            'stage_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:200'],
            'amount' => ['nullable', 'integer', 'between:1,1000000000000'],
            'party_id' => ['nullable', 'integer'],
            'owner_member_id' => ['nullable', 'integer'],
            'expected_close_on' => ['nullable', 'date'],
            'bill' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $moved = $this->deals->move(
            $workspace,
            $row,
            (int) $validated['stage_id'],
            $context->member(),
            $validated,
        );

        return response()->json(['deal' => CrmPayload::deal($moved->load('stage', 'party', 'document', 'pipeline'))]);
    }

    public function win(Request $request, SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');

        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'between:1,1000000000000'],
            'party_id' => ['nullable', 'integer'],
            'bill' => ['nullable', 'boolean'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $won = $this->deals->win($workspace, $row, $context->member(), $validated);

        return response()->json(['deal' => CrmPayload::deal($won->load('stage', 'party', 'document', 'pipeline'))]);
    }

    public function lose(Request $request, SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $lost = $this->deals->lose($workspace, $row, $validated['reason'] ?? null, $context->member());

        return response()->json(['deal' => CrmPayload::deal($lost->load('stage', 'party', 'document'))]);
    }

    public function reopen(Request $request, SuiteContext $context, int $deal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Deal::class, $deal, 'No such deal in this workspace.');

        $validated = $request->validate(['stage_id' => ['required', 'integer']]);
        $open = $this->deals->reopen($workspace, $row, (int) $validated['stage_id']);

        return response()->json(['deal' => CrmPayload::deal($open->load('stage', 'party', 'document'))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$presence, 'string', 'min:2', 'max:160'],
            'amount' => [$presence, 'integer', 'between:1,1000000000000'],
            'pipeline_id' => ['nullable', 'integer'],
            'stage_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'lead_id' => ['nullable', 'integer'],
            'owner_member_id' => ['nullable', 'integer'],
            'expected_close_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
