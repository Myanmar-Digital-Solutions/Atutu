<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Services\PurchaseOrderService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Purchase orders: the asking, the arrival, and the bill the arrival earns.
 *
 * An order never posts to the ledger, so nothing here can move money — the only
 * endpoint that touches the books is the one that raises the bill.
 */
class PurchaseOrderController extends AccountingController
{
    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Document::ORDER_STATUSES).',draft,all'],
            'party_id' => ['nullable', 'integer'],
        ]);

        [$from, $to] = $this->period($request);

        $query = Document::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->where('kind', Document::KIND_ORDER)
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->when(($validated['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $validated['status']))
            ->when($validated['party_id'] ?? null, fn ($q, $id) => $q->where('party_id', (int) $id));

        // The order belongs to the rows only: an aggregate carrying it asks
        // MySQL for a column that no GROUP BY explains.
        $rows = (clone $query)->latest('id')->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Document $order): array => BooksPayload::document($order),
            [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'value' => (int) $query->selectRaw('coalesce(sum(grand_total), 0) as total')->first()?->total,
                'outstanding' => (int) Document::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('kind', Document::KIND_ORDER)
                    ->whereIn('status', [Document::STATUS_ORDERED, Document::STATUS_PARTIALLY_RECEIVED])
                    ->sum('grand_total'),
            ],
        ));
    }

    public function store(Request $request, SuiteContext $context, PurchaseOrderService $orders): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate($this->rules());

        $order = $orders->create($workspace, $context->member(), $validated, array_values((array) ($validated['items'] ?? [])));

        if ((bool) ($validated['place'] ?? false)) {
            $order = $orders->place($order);
        }

        return response()->json(['order' => BooksPayload::document($order->load('items'))], 201);
    }

    public function show(SuiteContext $context, PurchaseOrderService $orders, int $document): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $order = $this->order($context, $document);

        return response()->json([
            'order' => BooksPayload::document($order->load('items.taxRate', 'convertedTo')),
            'receipt' => $orders->receiptSummary($order),
        ]);
    }

    public function update(
        Request $request,
        SuiteContext $context,
        PurchaseOrderService $orders,
        int $document,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $order = $this->order($context, $document);
        $validated = $request->validate($this->rules(false));

        $order = $orders->update(
            $workspace,
            $order,
            $validated,
            isset($validated['items']) ? array_values((array) $validated['items']) : null,
        );

        return response()->json(['order' => BooksPayload::document($order->load('items'))]);
    }

    public function place(SuiteContext $context, PurchaseOrderService $orders, int $document): JsonResponse
    {
        $this->authorize($context);

        return response()->json(['order' => BooksPayload::document($orders->place($this->order($context, $document)))]);
    }

    /**
     * Record a delivery. Lines may arrive in several goes.
     */
    public function receive(
        Request $request,
        SuiteContext $context,
        PurchaseOrderService $orders,
        int $document,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $order = $this->order($context, $document);
        $validated = $request->validate([
            'on' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $order = $orders->receive(
            $workspace,
            $order,
            array_values((array) $validated['lines']),
            isset($validated['on']) && $validated['on'] !== '' ? now()->parse((string) $validated['on']) : null,
        );

        return response()->json([
            'order' => BooksPayload::document($order->load('items')),
            'receipt' => $orders->receiptSummary($order),
        ]);
    }

    /**
     * Bill for what arrived. The bill is issued on the spot unless the merchant
     * would rather look at it first.
     */
    public function toBill(
        Request $request,
        SuiteContext $context,
        PurchaseOrderService $orders,
        int $document,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $order = $this->order($context, $document);
        $validated = $request->validate([
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'issue' => ['nullable', 'boolean'],
        ]);

        $bill = $orders->toBill($workspace, $order, $context->member(), $validated);

        return response()->json([
            'bill' => BooksPayload::document($bill->load('items')),
            'order' => BooksPayload::document($order->fresh()->load('items')),
        ], 201);
    }

    public function cancel(
        Request $request,
        SuiteContext $context,
        PurchaseOrderService $orders,
        int $document,
    ): JsonResponse {
        $this->authorize($context);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        return response()->json([
            'order' => BooksPayload::document($orders->cancel($this->order($context, $document), $validated['reason'] ?? null)),
        ]);
    }

    private function order(SuiteContext $context, int $id): Document
    {
        $order = $this->find($context, Document::class, $id, 'No such document in this workspace.');

        abort_unless($order->isPurchaseOrder(), 422, 'That document is a '.$order->kind.', not a purchase order.');

        return $order->load('items');
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'party_id' => [$presence, 'integer'],
            'issue_date' => ['nullable', 'date'],
            'expected_on' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => [$create ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*.item_id' => ['nullable', 'integer'],
            'items.*.accounting_item_id' => ['nullable', 'integer'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:40'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer'],
            'items.*.expense_account_id' => ['nullable', 'integer'],
            'items.*.income_account_id' => ['nullable', 'integer'],
            'place' => ['sometimes', 'boolean'],
        ];
    }
}
