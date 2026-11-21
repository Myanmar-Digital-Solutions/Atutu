<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Desk\Models\Ticket;
use App\Modules\Desk\Services\ReportsService;
use App\Modules\Desk\Support\DeskPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;

/**
 * The opening screen of Desk: the queue, the lateness, and who is carrying what.
 */
class DeskDashboardController extends DeskController
{
    public function show(SuiteContext $context, ReportsService $reports): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $latest = Ticket::query()
            ->with('party', 'assignee.user')
            ->where('workspace_id', $workspace->id)
            ->open()
            ->orderByRaw('due_at is null, due_at')
            ->limit(5)
            ->get();

        return response()->json([
            'overview' => $reports->overview($workspace),
            'up_next' => $latest->map(static fn (Ticket $ticket): array => DeskPayload::ticket($ticket))->values()->all(),
        ]);
    }
}
