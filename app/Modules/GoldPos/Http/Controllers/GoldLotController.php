<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Services\StockService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One piece of gold, and everywhere it has been.
 *
 * A lot is not created from this screen: gold arrives on a buy, a melt, an
 * exchange, a forfeiture or a stock count, and the row here is what the counter
 * called it. The ledger beside it is the answer to the question a shop actually
 * asks — where did this weight go?
 */
class GoldLotController extends GoldPosController
{
    public function __construct(
        private readonly StockService $stock,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Lot::STATUSES).',in_stock,all'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Lot::KINDS)],
            'source' => ['nullable', 'string', 'in:'.implode(',', Lot::SOURCES)],
            'branch_id' => ['nullable', 'integer'],
            'fineness' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'party_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $like = $this->like($validated['q'] ?? null);
        $status = $validated['status'] ?? 'in_stock';

        $rows = Lot::query()
            ->with(['branch:id,name,code', 'item:id,name', 'party:id,name'])
            ->where('workspace_id', $workspace->id)
            ->when($status === 'in_stock', fn ($q) => $q->inStock())
            ->when(
                ! in_array($status, ['in_stock', 'all'], true),
                fn ($q) => $q->where('status', $status),
            )
            ->when(($validated['kind'] ?? null), fn ($q) => $q->where('kind', $validated['kind']))
            ->when(($validated['source'] ?? null), fn ($q) => $q->where('source', $validated['source']))
            ->when(($validated['branch_id'] ?? null), fn ($q) => $q->where('branch_id', (int) $validated['branch_id']))
            ->when(($validated['fineness'] ?? null), fn ($q) => $q->where('fineness', (int) $validated['fineness']))
            ->when(($validated['party_id'] ?? null), fn ($q) => $q->where('party_id', (int) $validated['party_id']))
            ->when($like !== null, fn ($q) => $q->where(
                static fn ($inner) => $inner->where('number', 'like', $like)->orWhere('label', 'like', $like),
            ))
            ->orderByDesc('id')
            ->paginate($this->perPage($request), ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json($this->page(
            $rows,
            static fn (Lot $lot): array => GoldPayload::lot($lot, $units, $unit),
        ));
    }

    public function show(Request $request, SuiteContext $context, int $lot): JsonResponse
    {
        $this->authorize($context);
        $units = $this->units($context);
        $row = $this->find($context, Lot::class, $lot, 'That is not a lot of gold in this workspace.');

        return response()->json([
            'lot' => GoldPayload::lot(
                $row->load(['branch', 'item', 'party', 'meltedFrom', 'movements.ticket', 'pawns']),
                $units,
                $this->unit($request, $context),
            ),
            'pawns' => $row->pawns->map(static fn ($pawn): array => [
                'id' => (int) $pawn->id,
                'number' => $pawn->number,
                'status' => $pawn->status,
            ])->values()->all(),
        ]);
    }

    public function ledger(Request $request, SuiteContext $context, int $lot): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $row = $this->find($context, Lot::class, $lot, 'That is not a lot of gold in this workspace.');

        $rows = $this->stock->ledgerFor($row, $this->day($request));

        return response()->json([
            'lot' => GoldPayload::lot($row->load('branch'), $units, $unit),
            'data' => $this->weigh($rows, $units, $unit),
            'meta' => ['total' => count($rows), 'book_weight_ug' => $rows === [] ? 0 : (int) end($rows)['running_ug']],
        ]);
    }
}
