<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\Rate;
use App\Modules\GoldPos\Services\BranchService;
use App\Modules\GoldPos\Services\PawnService;
use App\Modules\GoldPos\Services\RateService;
use App\Modules\GoldPos\Services\ReportsService;
use App\Modules\GoldPos\Services\StockService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The screen a shop opens first: what is on the shelf, what it is worth at
 * today's card, what crossed the counter, and what is owed against other
 * people's gold.
 */
class GoldCounterController extends GoldPosController
{
    public function __construct(
        private readonly ReportsService $reports,
        private readonly RateService $rates,
        private readonly StockService $stock,
        private readonly PawnService $pawns,
        private readonly BranchService $branches,
    ) {}

    public function show(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $branchId = $this->branchId($request);
        $on = $this->day($request);

        return response()->json([
            'snapshot' => $this->reports->snapshot($workspace, $branchId, $on),
            'branches' => $this->branches->list($workspace)->map(static fn ($branch): array => GoldPayload::branch($branch))->values()->all(),
            'card' => [
                'buy' => $this->rates->card($workspace, Rate::KIND_BUY, $branchId, $on),
                'sell' => $this->rates->card($workspace, Rate::KIND_SELL, $branchId, $on),
            ],
            'terms' => $this->pawns->terms($workspace),
            'units' => GoldPayload::units($units),
            'ladder' => $this->rates->ladder($workspace),
            'recent' => GoldTicket::query()
                ->where('workspace_id', $workspace->id)
                ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                ->with(['branch:id,name,code', 'party:id,name'])
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn (GoldTicket $ticket): array => GoldPayload::ticket($ticket, $units))
                ->values()
                ->all(),
            'overdue' => Pawn::query()
                ->where('workspace_id', $workspace->id)
                ->due($on->toDateString())
                ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                ->with(['branch:id,name,code', 'party:id,name,phone'])
                ->orderBy('due_on')
                ->limit(10)
                ->get()
                ->map(fn (Pawn $pawn): array => GoldPayload::pawn($pawn, $units) + [
                    'interest_due' => $this->pawns->interestDue($pawn, $on),
                ])
                ->values()
                ->all(),
            'out_of_step' => $this->stock->reconcile($workspace, $branchId),
        ]);
    }
}
