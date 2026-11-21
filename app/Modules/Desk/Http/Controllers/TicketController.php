<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Desk\Models\Ticket;
use App\Modules\Desk\Services\TicketService;
use App\Modules\Desk\Support\DeskPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The queue the support team works: what came in, who owns it, and what is late.
 */
class TicketController extends DeskController
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly SavedViewService $views,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Ticket::STATUSES).',open,all'],
            'priority' => ['nullable', 'string', 'in:'.implode(',', Ticket::PRIORITIES)],
            'channel' => ['nullable', 'string', 'in:'.implode(',', Ticket::CHANNELS)],
            'party_id' => ['nullable', 'integer'],
            'assignee_member_id' => ['nullable', 'integer'],
            'unassigned' => ['nullable', 'boolean'],
            'overdue' => ['nullable', 'boolean'],
            'breached' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', 'integer'],
        ]);

        // A saved view only narrows what this person could already read.
        $view = $this->views->requested($workspace, $context->member(), SuiteSubjects::TICKET, $validated['view'] ?? null);

        $like = $this->like($validated['q'] ?? null);
        $status = $validated['status'] ?? 'open';

        $rows = Ticket::query()
            ->with('party', 'assignee.user', 'policy')
            ->where('workspace_id', $workspace->id)
            ->when($status === 'open', fn ($query) => $query->open())
            ->when(
                ! in_array($status, ['open', 'all'], true),
                fn ($query) => $query->where('status', $status),
            )
            ->when(
                ($validated['priority'] ?? null) !== null,
                fn ($query) => $query->where('priority', $validated['priority']),
            )
            ->when(
                ($validated['channel'] ?? null) !== null,
                fn ($query) => $query->where('channel', $validated['channel']),
            )
            ->when(
                ($validated['party_id'] ?? null) !== null,
                fn ($query) => $query->where('party_id', (int) $validated['party_id']),
            )
            ->when(
                ($validated['assignee_member_id'] ?? null) !== null,
                fn ($query) => $query->where('assignee_member_id', (int) $validated['assignee_member_id']),
            )
            ->when($validated['unassigned'] ?? false, fn ($query) => $query->whereNull('assignee_member_id'))
            ->when(
                $validated['overdue'] ?? false,
                fn ($query) => $query->open()->whereNotNull('due_at')->where('due_at', '<', now()),
            )
            ->when($validated['breached'] ?? false, fn ($query) => $query->breached())
            ->when($like !== null, function ($query) use ($like) {
                $query->where(static fn ($q) => $q
                    ->where('subject', 'like', $like)
                    ->orWhere('number', 'like', $like));
            })
            // Applied before the queue's own ordering so the arranged sort wins
            // and escalation only breaks a tie inside it.
            ->when($view !== null, fn ($query) => $this->views->apply($query, $view))
            ->orderByRaw('case when status = ? then 1 else 0 end, due_at is null, due_at', [Ticket::STATUS_ESCALATED])
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Ticket $ticket): array => DeskPayload::ticket($ticket),
        ));
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $ticket = $this->tickets->save($workspace, $this->rules($request, true), null, $context->member());

        return response()->json(['ticket' => DeskPayload::ticket($ticket->load('party', 'assignee.user', 'creator.user', 'policy'))], 201);
    }

    public function show(SuiteContext $context, int $ticket): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        return response()->json([
            'ticket' => DeskPayload::ticket($row->load('party', 'assignee.user', 'creator.user', 'policy')),
            'threads' => $row->threads()->with('author.user')->get()->map(
                static fn ($thread): array => DeskPayload::thread($thread),
            )->values()->all(),
        ]);
    }

    public function update(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');
        $updated = $this->tickets->save($workspace, $this->rules($request, false), $row, $context->member());

        return response()->json(['ticket' => DeskPayload::ticket($updated->load('party', 'assignee.user', 'policy'))]);
    }

    /**
     * Set a ticket aside for the customer, take it back, or raise it above the
     * agent who holds it. Finishing one is a different conversation.
     */
    public function status(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', [
                Ticket::STATUS_IN_PROGRESS,
                Ticket::STATUS_ON_HOLD,
                Ticket::STATUS_ESCALATED,
            ])],
        ]);

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->status(
                $workspace,
                $row,
                (string) $validated['status'],
                $context->member(),
            )->load('policy')),
        ]);
    }

    public function assign(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');
        $validated = $request->validate(['assignee_member_id' => ['nullable', 'integer']]);

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->assign($workspace, $row, $validated['assignee_member_id'] ?? null)->load('party')),
        ]);
    }

    public function resolve(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');
        $validated = $request->validate(['resolution' => ['required', 'string', 'max:5000']]);

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->resolve($workspace, $row, $validated['resolution'])),
        ]);
    }

    public function close(SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->close($workspace, $row)->load('policy')),
        ]);
    }

    public function reopen(SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->reopen($workspace, $row)->load('policy')),
        ]);
    }

    /**
     * What the customer said, written down by the person they said it to.
     *
     * Plenty of verdicts arrive by phone or at the counter, and a desk that only
     * counts the ones typed into its web page reports on the quiet customers.
     */
    public function satisfaction(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:'.Ticket::SATISFACTION_MIN.','.Ticket::SATISFACTION_MAX],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json([
            'ticket' => DeskPayload::ticket($this->tickets->rate($row, $validated)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'subject' => [$presence, 'string', 'min:3', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:'.implode(',', Ticket::PRIORITIES)],
            'channel' => ['nullable', 'string', 'in:'.implode(',', Ticket::CHANNELS)],
            'party_id' => [$presence, 'integer'],
            'assignee_member_id' => ['nullable', 'integer'],
            'due_at' => ['nullable', 'date'],
        ]);
    }
}
