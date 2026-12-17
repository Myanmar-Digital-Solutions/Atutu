<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\StockMovement;
use App\Modules\GoldPos\Services\StockService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shelf: what is held, what it is worth, and the in-and-out book that says how
 * it got there.
 *
 * Nothing here is maintained by hand — stock is the sum of the movements — so the
 * only way a screen can disagree with the drawer is a movement that was never
 * written. `reconcile` is the endpoint that finds those.
 */
class GoldStockController extends GoldPosController
{
    public function __construct(
        private readonly StockService $stock,
    ) {}

    public function show(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $branchId = $this->branchId($request);
        $on = $this->day($request);
        $hand = $this->stock->onHand($workspace, $branchId, $on);

        return response()->json([
            'on_hand' => $hand + GoldPayload::weight($units, $unit, (int) $hand['weight_ug']),
            'valued' => $this->stock->valueAtRates($workspace, $branchId, $on),
            'custody' => $this->stock->custody($workspace, $branchId),
            'by_fineness' => $this->weigh($this->stock->byFineness($workspace, $branchId, $on), $units, $unit),
            'by_kind' => $this->weigh($this->stock->byKind($workspace, $branchId, $on), $units, $unit),
            'as_of' => $on->toDateString(),
            'currency' => $workspace->currencyCode(),
        ]);
    }

    public function movements(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', StockMovement::KINDS)],
            'branch_id' => ['nullable', 'integer'],
            'lot_id' => ['nullable', 'integer'],
            'custody' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $rows = $this->stock->movements($workspace, $validated, $this->perPage($request, 100), (int) ($validated['page'] ?? 1));

        return response()->json($this->page(
            $rows,
            static fn (StockMovement $movement): array => GoldPayload::movement($movement, $units, $unit),
        ));
    }

    public function reconcile(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $branchId = $this->branchId($request);

        $rows = array_map(
            static fn (array $row): array => $row
                + GoldPayload::weight($units, $unit, (int) $row['weight_ug'])
                + ['moved_label' => GoldPayload::weight($units, $unit, (int) $row['moved_ug'])['weight_label']],
            $this->stock->reconcile($workspace, $branchId),
        );

        return response()->json([
            'data' => $rows,
            'meta' => [
                'total' => count($rows),
                'in_stock_lots' => Lot::query()
                    ->where('workspace_id', $workspace->id)
                    ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
                    ->inStock()
                    ->count(),
            ],
        ]);
    }
}
