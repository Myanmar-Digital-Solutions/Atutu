<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Services\ActivityService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The follow-ups: what was said, what was promised, and what is now late.
 */
class ActivityController extends CrmController
{
    public function __construct(private readonly ActivityService $activities) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', Activity::KINDS)],
            'deal_id' => ['nullable', 'integer'],
            'lead_id' => ['nullable', 'integer'],
            'assigned_member_id' => ['nullable', 'integer'],
            'state' => ['nullable', 'string', 'in:open,done,overdue,all'],
        ]);

        $state = $validated['state'] ?? 'all';

        $rows = Activity::query()
            ->with(['deal', 'lead', 'assignee.user'])
            ->selling()
            ->where('workspace_id', $workspace->id)
            ->when(($validated['kind'] ?? null) !== null, fn ($q) => $q->where('kind', $validated['kind']))
            ->when(($validated['deal_id'] ?? null) !== null, fn ($q) => $q->where('deal_id', (int) $validated['deal_id']))
            ->when(($validated['lead_id'] ?? null) !== null, fn ($q) => $q->where('lead_id', (int) $validated['lead_id']))
            ->when(
                ($validated['assigned_member_id'] ?? null) !== null,
                fn ($q) => $q->where('assigned_member_id', (int) $validated['assigned_member_id'])
            )
            ->when($state === 'open', fn ($q) => $q->outstanding())
            ->when($state === 'done', fn ($q) => $q->whereNotNull('done_at'))
            ->when($state === 'overdue', fn ($q) => $q->outstanding()->whereNotNull('due_at')->where('due_at', '<', now()))
            ->orderByRaw('due_at is null, due_at desc, id desc')
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Activity $activity): array => CrmPayload::activity($activity),
        ));
    }

    /**
     * The list a salesperson opens first: what is owed, soonest first.
     */
    public function queue(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'mine' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $queue = $this->activities->queue(
            $workspace,
            ($validated['mine'] ?? false) ? $context->member() : null,
            (int) ($validated['limit'] ?? 50),
        );

        return response()->json([
            'data' => $queue['rows']
                ->map(static fn (Activity $activity): array => CrmPayload::activity($activity))
                ->values()
                ->all(),
            'meta' => [
                'total' => $queue['total'],
                'overdue' => $queue['overdue'],
                'due_within_3_days' => $queue['soon'],
            ],
        ]);
    }

    public function show(SuiteContext $context, int $activity): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Activity::class, $activity, 'No such activity in this workspace.');

        return response()->json(['activity' => CrmPayload::activity($row)]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $activity = $this->activities->save(
            $workspace,
            $this->rules($request, true),
            null,
            $context->member(),
        );

        return response()->json(['activity' => CrmPayload::activity($activity)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $activity): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Activity::class, $activity, 'No such activity in this workspace.');
        $updated = $this->activities->save($workspace, $this->rules($request, false), $row, $context->member());

        return response()->json(['activity' => CrmPayload::activity($updated)]);
    }

    public function complete(SuiteContext $context, int $activity): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Activity::class, $activity, 'No such activity in this workspace.');

        return response()->json(['activity' => CrmPayload::activity($this->activities->complete($workspace, $row))]);
    }

    public function reopen(SuiteContext $context, int $activity): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Activity::class, $activity, 'No such activity in this workspace.');

        return response()->json(['activity' => CrmPayload::activity($this->activities->reopen($workspace, $row))]);
    }

    public function destroy(SuiteContext $context, int $activity): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Activity::class, $activity, 'No such activity in this workspace.');
        $row->delete();

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'kind' => [$presence, 'string', 'in:'.implode(',', Activity::KINDS)],
            'title' => [$presence, 'string', 'min:2', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'deal_id' => ['nullable', 'integer'],
            'lead_id' => ['nullable', 'integer'],
            'assigned_member_id' => ['nullable', 'integer'],
            'due_at' => ['nullable', 'date'],
        ]);
    }
}
