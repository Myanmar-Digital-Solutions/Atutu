<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Desk\Services\CannedResponseService;
use App\Modules\Desk\Services\ThreadService;
use App\Modules\Desk\Support\DeskPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What was said about a ticket, oldest first.
 */
class ThreadController extends DeskController
{
    public function __construct(
        private readonly ThreadService $threads,
        private readonly CannedResponseService $responses,
    ) {}

    public function index(SuiteContext $context, int $ticket): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        return response()->json([
            'threads' => $row->threads()->with('author.user')->get()
                ->map(static fn (Thread $thread): array => DeskPayload::thread($thread))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Ticket::class, $ticket, 'No such ticket in this workspace.');

        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', Thread::KINDS)],
            'body' => ['nullable', 'string', 'max:10000'],
            'canned_response_id' => ['nullable', 'integer', 'min:1'],
        ]);

        // The saved answer fills in the sentence the agent would have typed; the
        // ticket it is sent on decides what its placeholders mean.
        if (($validated['canned_response_id'] ?? null) !== null) {
            $expanded = $this->responses->expand(
                $workspace,
                $row->loadMissing('party', 'workspace'),
                $validated['canned_response_id'],
                $context->member(),
            );

            $typed = trim((string) ($validated['body'] ?? ''));
            $validated['body'] = $typed === ''
                ? $expanded['body']
                : $typed."\n\n".$expanded['body'];
            $validated['kind'] ??= $expanded['response']->kind;
        }

        return response()->json([
            'thread' => DeskPayload::thread($this->threads->add($workspace, $row, $validated, $context->member())),
        ], 201);
    }
}
