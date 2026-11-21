<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Desk\Models\SlaPolicy;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Desk\Services\SlaService;
use App\Modules\Desk\Support\DeskPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The promises the shop makes, and what it does about breaking them.
 *
 * Reading the policies is a support agent's business; rewriting them is not, since
 * a deadline an agent can move is a deadline nobody is held to. So writes ask for
 * the manage floor and every change re-promises the live tickets it covers — the
 * edit is the moment the new rule becomes true for the work already in progress.
 */
class SlaPolicyController extends DeskController
{
    public function __construct(private readonly SlaService $sla) {}

    public function index(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $rows = SlaPolicy::query()
            ->with('escalateTo.user')
            ->where('workspace_id', $workspace->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return response()->json([
            'policies' => $rows->map(static fn (SlaPolicy $policy): array => DeskPayload::policy($policy))->values()->all(),
            'measured' => Ticket::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', Ticket::OPEN_STATUSES)
                ->whereNotNull('sla_policy_id')
                ->count(),
            'breached' => Ticket::query()
                ->where('workspace_id', $workspace->id)
                ->breached()
                ->count(),
            'timezone' => $workspace->timezone,
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);

        $policy = $this->sla->save($workspace, $this->rules($request, true), null);

        return response()->json(['policy' => DeskPayload::policy($policy->load('escalateTo.user'))], 201);
    }

    public function update(Request $request, SuiteContext $context, int $policy): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, SlaPolicy::class, $policy, 'No such promise policy here.');

        return response()->json([
            'policy' => DeskPayload::policy($this->sla->save($workspace, $this->rules($request, false), $row)->load('escalateTo.user')),
        ]);
    }

    public function destroy(SuiteContext $context, int $policy): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->find($context, SlaPolicy::class, $policy, 'No such promise policy here.');

        $this->sla->remove($row);

        return response()->json(['removed' => true, 'name' => $row->name]);
    }

    /**
     * What the desk would promise a ticket of this shape, starting now.
     *
     * A shop writes a rule to find out what it commits to; the answer should not
     * have to wait for a customer to complain.
     */
    public function preview(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $validated = $request->validate([
            'priority' => ['nullable', 'string', 'in:'.implode(',', Ticket::PRIORITIES)],
            'channel' => ['nullable', 'string', 'in:'.implode(',', Ticket::CHANNELS)],
        ]);

        $ticket = new Ticket([
            'priority' => $validated['priority'] ?? Ticket::PRIORITY_MEDIUM,
            'channel' => $validated['channel'] ?? Ticket::CHANNEL_WEB,
            'status' => Ticket::STATUS_OPEN,
        ]);

        $policy = $this->sla->pick($workspace, $ticket);
        $from = now();

        return response()->json([
            'policy' => $policy === null ? null : DeskPayload::policy($policy->load('escalateTo.user')),
            'would_promise' => $policy === null ? null : [
                'first_response_due_at' => $policy->first_response_mins === null
                    ? null
                    : $this->sla->deadline($from, (int) $policy->first_response_mins, $policy, $workspace)->toIso8601String(),
                'resolution_due_at' => $policy->resolution_mins === null
                    ? null
                    : $this->sla->deadline($from, (int) $policy->resolution_mins, $policy, $workspace)->toIso8601String(),
            ],
            'fallback' => $policy === null ? [
                'first_response_due_at' => $from->copy()->addHours(Ticket::SLA_HOURS[$ticket->priority])->toIso8601String(),
                'note' => 'No policy covers this ticket, so the hours that go with the urgency stand.',
            ] : null,
        ]);
    }

    /**
     * Measure the desk now, rather than waiting for the next scheduled pass.
     */
    public function sweep(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);

        return response()->json(['sla' => $this->sla->sweep($workspace)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$presence, 'string', 'min:2', 'max:120'],
            'status' => ['nullable', 'string', 'in:'.implode(',', SlaPolicy::STATUSES)],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'priorities' => ['nullable', 'array'],
            'priorities.*' => ['string', 'in:'.implode(',', Ticket::PRIORITIES)],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['string', 'in:'.implode(',', Ticket::CHANNELS)],
            'first_response_mins' => ['nullable', 'integer', 'between:'.SlaPolicy::MIN_TARGET.','.SlaPolicy::MAX_TARGET],
            'resolution_mins' => ['nullable', 'integer', 'between:'.SlaPolicy::MIN_TARGET.','.SlaPolicy::MAX_TARGET],
            'work_week' => ['nullable', 'array', 'max:7'],
            'work_week.*' => ['integer', 'between:1,7'],
            'work_start' => ['nullable', 'date_format:H:i'],
            'work_end' => ['nullable', 'date_format:H:i'],
            'pause_statuses' => ['nullable', 'array'],
            'pause_statuses.*' => ['string', 'in:'.implode(',', Ticket::OPEN_STATUSES)],
            'escalate_priority' => ['nullable', 'string', 'in:'.implode(',', Ticket::PRIORITIES)],
            'escalate_to_member_id' => ['nullable', 'integer'],
        ]);
    }
}
