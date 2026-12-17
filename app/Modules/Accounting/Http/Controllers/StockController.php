<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Models\StockMove;
use App\Modules\Accounting\Services\StockService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The shelf: what is on it, what moved it, and the merchant's own correction.
 *
 * No route here writes a current quantity. The figure a read returns is the sum
 * of the movements beside it, and those movements are written by the documents
 * that caused them, so the shelf cannot drift away from the papers a merchant can
 * still pull out of the drawer. One adjustment is typed, and it has to say why.
 */
class StockController extends AccountingController
{
    /**
     * What is on the shelves now, what it is worth at the cost the catalogue
     * records, and which items are asking to be bought again.
     */
    public function index(Request $request, SuiteContext $context, StockService $stock): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'state' => ['nullable', 'string', 'in:all,ok,low,out'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $summary = $stock->summary($workspace, (string) ($validated['state'] ?? 'all'), $validated['q'] ?? null);

        return response()->json([
            'data' => array_map(static fn (array $row): array => self::shelfRow($row), $summary['rows']),
            'meta' => [
                'totals' => $summary['totals'],
                'currency' => $workspace->currencyCode(),
                'states' => ['ok', 'low', 'out'],
            ],
        ]);
    }

    /**
     * The story behind one shelf figure, newest first.
     */
    public function moves(
        Request $request,
        SuiteContext $context,
        StockService $stock,
        int $item,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Item::class, $item, 'No such item in this workspace.');
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $moves = $stock->movements($workspace, $row, (int) ($validated['limit'] ?? 50));

        return response()->json([
            'data' => $moves->map(static fn (StockMove $move): array => BooksPayload::stockMove($move))->values()->all(),
            'meta' => [
                'item_id' => (int) $row->id,
                'name' => $row->name,
                'unit' => $row->unit,
                'tracked' => (bool) $row->track_stock,
                'quantity_on_hand' => self::onHand($stock, $workspace, $row),
                'count' => $moves->count(),
            ],
        ]);
    }

    /**
     * A count, a breakage, a thing found behind a shelf: the only movement not
     * caused by a document, so the only one the merchant has to justify.
     */
    public function adjust(Request $request, SuiteContext $context, StockService $stock, int $item): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Item::class, $item, 'No such item in this workspace.');
        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'between:-1000000000,1000000000'],
            'reason' => ['required', 'string', 'min:2', 'max:255'],
            'on' => ['nullable', 'date'],
        ]);

        $move = $stock->adjust(
            $workspace,
            $row,
            (float) $validated['quantity'],
            (string) $validated['reason'],
            Carbon::parse((string) ($validated['on'] ?? Carbon::today()->toDateString()))->startOfDay(),
            $context->member()?->user_id,
        );

        return response()->json([
            'move' => BooksPayload::stockMove($move->load('document')),
            'quantity_on_hand' => self::onHand($stock, $workspace, $row),
        ], 201);
    }

    /**
     * A shelf row is the catalogue entry read alongside the count, so the desk
     * can name the item, show what it is worth and offer the next paper without
     * a second call. The accounts and tax ride along because they are already
     * decided — a screen about quantities has no business asking again.
     *
     * @param  array{item: Item, quantity_on_hand: float, reorder_point: float, stock_value: int, state: string}  $row
     * @return array<string, mixed>
     */
    private static function shelfRow(array $row): array
    {
        return BooksPayload::catalogItem($row['item']) + [
            'track_stock' => true,
            'quantity_on_hand' => $row['quantity_on_hand'],
            'reorder_point' => $row['reorder_point'],
            'stock_value' => $row['stock_value'],
            'stock_state' => $row['state'],
        ];
    }

    private static function onHand(StockService $stock, $workspace, Item $item): float
    {
        return $stock->onHand($workspace, [(int) $item->id])[(int) $item->id] ?? 0.0;
    }
}
