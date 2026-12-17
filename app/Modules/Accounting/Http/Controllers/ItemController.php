<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Services\ItemService;
use App\Modules\Accounting\Services\StockService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The Books item catalogue.
 *
 * The list answers one question — what may this workspace put on a line — and it
 * answers it with the accounts and the tax already decided, so a document form
 * never has to ask the merchant the same thing twice.
 */
class ItemController extends AccountingController
{
    public function __construct(
        private readonly ItemService $items,
    ) {}

    public function index(Request $request, SuiteContext $context, StockService $stock): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', Item::KINDS).',all'],
            'status' => ['nullable', 'string', 'in:active,archived,all'],
            'q' => ['nullable', 'string', 'max:80'],
            'stock' => ['nullable', 'string', 'in:tracked,all'],
        ]);

        $rows = Item::query()
            ->with(['incomeAccount', 'purchaseAccount', 'taxRate', 'master'])
            ->withCount('lines')
            ->where('workspace_id', $workspace->id)
            ->when(($validated['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $validated['kind']))
            ->when(($validated['status'] ?? 'active') !== 'all', function ($q) use ($validated) {
                $q->where('is_active', ($validated['status'] ?? 'active') === 'active');
            })
            ->when(($validated['stock'] ?? 'all') === 'tracked', fn ($q) => $q->where('track_stock', true))
            ->when($validated['q'] ?? null, function ($q) use ($validated) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $validated['q']).'%';

                $q->where(static fn ($inner) => $inner
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like));
            })
            ->orderBy('name')
            ->get();

        $onHand = $stock->onHand($workspace, $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        return response()->json([
            'data' => $rows->map(static fn (Item $item): array => BooksPayload::catalogItem($item)
                + self::stockFields($item, $onHand[(int) $item->id] ?? null))->all(),
            'meta' => [
                'total' => $rows->count(),
                'tracked' => $rows->where('track_stock', true)->count(),
                'stock_value' => $rows->where('track_stock', true)
                    ->sum(static fn (Item $item): int => (int) floor(($onHand[(int) $item->id] ?? 0) * (int) $item->purchase_price)),
                'kinds' => Item::KINDS,
            ],
        ]);
    }

    /**
     * What the shelf says about this item, beside what the catalogue says.
     *
     * The value is the count at the cost the merchant set — a reading of the
     * catalogue, not a ledger balance. Nothing here moves money.
     *
     * @param  array<int, float>  $onHand
     * @return array<string, mixed>
     */
    private static function stockFields(Item $item, ?float $quantity): array
    {
        if (! $item->track_stock) {
            return ['track_stock' => false, 'quantity_on_hand' => null, 'stock_value' => null, 'stock_state' => null];
        }

        $quantity = round((float) ($quantity ?? 0), 3);

        return [
            'quantity_on_hand' => $quantity,
            'stock_value' => (int) floor($quantity * (int) $item->purchase_price),
            'stock_state' => StockService::state($item, $quantity),
        ];
    }

    /**
     * The lines a document form offers, priced and accounted for the side of the
     * trade it is being used on.
     */
    public function options(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'direction' => ['nullable', 'string', 'in:in,out'],
        ]);

        return response()->json([
            'data' => $this->items->options(
                $workspace,
                ($validated['direction'] ?? Document::DIRECTION_IN) === Document::DIRECTION_OUT
                    ? Document::DIRECTION_OUT
                    : Document::DIRECTION_IN,
            ),
        ]);
    }

    /**
     * The platform item master, so a workspace can adopt something Atutu already
     * describes rather than typing it in again.
     */
    public function masters(Request $request, SuiteContext $context): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
        ]);

        $rows = MarketPriceItem::query()
            ->with('category')
            ->where('is_active', true)
            ->when($validated['q'] ?? null, function ($q) use ($validated) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $validated['q']).'%';

                $q->where(static fn ($inner) => $inner
                    ->where('name', 'like', $like)
                    ->orWhere('name_myanmar', 'like', $like));
            })
            ->orderBy('name')
            ->limit(40)
            ->get();

        return response()->json([
            'data' => $rows->map(static fn (MarketPriceItem $item): array => [
                'id' => (int) $item->id,
                'name' => $item->name,
                'name_myanmar' => $item->name_myanmar,
                'unit' => $item->unit,
                'category' => $item->category?->name,
            ])->all(),
        ]);
    }

    public function show(SuiteContext $context, StockService $stock, int $item): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Item::class, $item, 'No such item in this workspace.');

        return response()->json([
            'item' => BooksPayload::catalogItem($row->load(['incomeAccount', 'purchaseAccount', 'taxRate', 'master'])->loadCount('lines'))
                + self::stockFields($row, $stock->onHand($workspace, [(int) $row->id])[(int) $row->id] ?? 0.0),
            // The line is a historical copy, so this is a ledger of where the
            // item was sold or bought, not a live view of the catalogue entry.
            'used_in' => DocumentItem::query()
                ->with(['document.party'])
                ->where('accounting_item_id', $row->id)
                ->whereHas('document', fn ($q) => $q->where('workspace_id', $workspace->id))
                ->latest('id')
                ->limit(25)
                ->get()
                ->map(static function (DocumentItem $line): array {
                    $document = $line->document;

                    return [
                        'id' => (int) $line->id,
                        'document_id' => $document === null ? null : (int) $document->id,
                        'number' => $document?->number,
                        'kind' => $document?->kind,
                        'status' => $document?->status,
                        'party' => $document?->party?->name,
                        'on' => $document?->issue_date?->toDateString(),
                        'currency' => $document?->currency,
                        'description' => $line->description,
                        'quantity' => (float) $line->quantity,
                        'unit_price' => (int) $line->unit_price,
                        'line_total' => (int) $line->line_total,
                    ];
                })
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context, StockService $stock): JsonResponse
    {
        $workspace = $this->authorize($context);
        $item = $this->items->save($workspace, $request->validate($this->rules()), null, $context->member());

        return response()->json([
            'item' => $this->withStock($workspace, $item->load(['incomeAccount', 'purchaseAccount', 'taxRate']), $stock),
        ], 201);
    }

    public function update(Request $request, SuiteContext $context, StockService $stock, int $item): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Item::class, $item, 'No such item in this workspace.');

        // The count a merchant stood in front of and wrote down belongs to the
        // day it was taken. Changing it afterwards is a correction, and a
        // correction has to be one, with a reason beside it.
        if ($request->filled('opening_quantity')) {
            throw ValidationException::withMessages([
                'opening_quantity' => ['Opening stock is entered when the item is created. Count it again and adjust it, so the reason is kept.'],
            ]);
        }

        $saved = $this->items->save($workspace, $request->validate($this->rules(false)), $row, $context->member());

        return response()->json([
            'item' => $this->withStock($workspace, $saved->load(['incomeAccount', 'purchaseAccount', 'taxRate']), $stock),
        ]);
    }

    private function withStock(SuiteWorkspace $workspace, Item $item, StockService $stock): array
    {
        return BooksPayload::catalogItem($item)
            + self::stockFields($item, $stock->onHand($workspace, [(int) $item->id])[(int) $item->id] ?? 0.0);
    }

    public function archive(SuiteContext $context, int $item): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Item::class, $item, 'No such item in this workspace.');

        return response()->json(['item' => BooksPayload::catalogItem($this->items->archive($workspace, $row))]);
    }

    /**
     * What the catalogue entry would look like before it is written, so the form
     * can show the merchant what adopting a platform item costs them.
     */
    public function preview(SuiteContext $context, int $item): JsonResponse
    {
        $workspace = $this->authorize($context);

        return response()->json(['item' => $this->items->fromMaster($workspace, $item)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:2', 'max:160'],
            'code' => ['nullable', 'string', 'max:32'],
            'item_id' => ['nullable', 'integer'],
            'kind' => [$presence, 'string', 'in:'.implode(',', Item::KINDS)],
            'unit' => ['nullable', 'string', 'max:40'],
            'income_account_id' => ['nullable', 'integer'],
            'purchase_account_id' => ['nullable', 'integer'],
            'tax_rate_id' => ['nullable', 'integer'],
            'sales_price' => ['nullable', 'integer', 'min:0'],
            'purchase_price' => ['nullable', 'integer', 'min:0'],
            'track_stock' => ['sometimes', 'boolean'],
            'reorder_point' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'opening_quantity' => ['nullable', 'numeric', 'min:-1000000000', 'max:1000000000'],
            'opening_on' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
