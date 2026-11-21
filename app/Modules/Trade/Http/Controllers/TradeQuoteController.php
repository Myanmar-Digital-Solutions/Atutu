<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeNegotiationResource;
use App\Modules\Trade\Http\Resources\TradeQuoteResource;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Services\NegotiationService;
use App\Modules\Trade\Services\QuoteService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeQuoteController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly QuoteService $quotes,
        private readonly NegotiationService $negotiations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeQuote::STATUSES)],
            'rfq_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeQuote::query()
            ->with(['items', 'supplierOrg.supplierProfile', 'rfq'])
            ->when($organizationIds->isNotEmpty(), fn ($query) => $query->whereIn('supplier_org_id', $organizationIds->all()))
            ->when($organizationIds->isEmpty(), fn ($query) => $query->where('created_by', $request->user()->id))
            ->when(isset($validated['rfq_id']), fn ($query) => $query->where('rfq_id', (int) $validated['rfq_id']))
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return $this->paginated($request, $paginator);
    }

    public function store(Request $request, TradeRfq $rfq): JsonResponse
    {
        $validated = $request->validate([
            ...$this->itemRules(),
            'organization_id' => ['required', 'integer', 'min:1', 'exists:trade_organizations,id'],
            'incoterm' => ['nullable', 'string', 'max:8'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'valid_until' => ['nullable', 'date', 'after:now'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'sample_available' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $organization = $this->access->resolveOrganization($request->user(), (int) $validated['organization_id']);

        $quote = $this->quotes->create($request->user(), $organization, $rfq, $validated);
        $quote->load(['items', 'rfq', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeQuoteResource($quote))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeQuote $quote): JsonResponse
    {
        $this->access->assertCanViewQuote($request->user(), $quote);

        $quote->load(['items', 'rfq.buyerOrg', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeQuoteResource($quote))->resolve($request),
        ]);
    }

    public function update(Request $request, TradeQuote $quote): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['sometimes', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.trades.rfq.max_items', 20))],
            'items.*.name' => ['required', 'string', 'max:180'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required', 'integer', 'min:1'],
            'items.*.rfq_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
            'incoterm' => ['nullable', 'string', 'max:8'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'valid_until' => ['nullable', 'date', 'after:now'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'sample_available' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $quote = $this->quotes->update($request->user(), $quote, $validated);
        $quote->load(['items', 'rfq', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeQuoteResource($quote))->resolve($request),
        ]);
    }

    public function send(Request $request, TradeQuote $quote): JsonResponse
    {
        $quote = $this->quotes->send($request->user(), $quote);
        $quote->load(['items', 'rfq', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeQuoteResource($quote))->resolve($request),
        ]);
    }

    public function revise(Request $request, TradeQuote $quote): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['sometimes', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.trades.rfq.max_items', 20))],
            'items.*.name' => ['required', 'string', 'max:180'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required', 'integer', 'min:1'],
            'items.*.rfq_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
            'incoterm' => ['nullable', 'string', 'max:8'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'valid_until' => ['nullable', 'date', 'after:now'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'sample_available' => ['nullable', 'boolean'],
        ]);

        $revision = $this->quotes->revise($request->user(), $quote, $validated);
        $revision->load(['items', 'rfq', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeQuoteResource($revision))->resolve($request),
        ], 201);
    }

    public function withdraw(Request $request, TradeQuote $quote): JsonResponse
    {
        $quote = $this->quotes->withdraw($request->user(), $quote);

        return response()->json([
            'data' => (new TradeQuoteResource($quote->load(['items', 'rfq', 'supplierOrg'])))->resolve($request),
        ]);
    }

    public function reject(Request $request, TradeQuote $quote): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $quote = $this->quotes->reject($request->user(), $quote, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new TradeQuoteResource($quote->load(['items', 'rfq', 'supplierOrg'])))->resolve($request),
        ]);
    }

    public function accept(Request $request, TradeQuote $quote): JsonResponse
    {
        $quote = $this->quotes->accept($request->user(), $quote);
        $quote->load([
            'items',
            'rfq.buyerOrg',
            'supplierOrg.supplierProfile',
            'order.buyerOrg',
            'order.sellerOrg',
            'order.escrowHold',
            'order.contract',
        ]);

        return response()->json([
            'data' => (new TradeQuoteResource($quote))->resolve($request),
        ]);
    }

    public function openNegotiation(Request $request, TradeQuote $quote): JsonResponse
    {
        $this->access->assertCanViewQuote($request->user(), $quote);

        $validated = $request->validate([
            'subject' => ['nullable', Rule::in([
                'price', 'quantity', 'delivery', 'payment_terms', 'mixed',
            ])],
            'offer' => ['nullable', 'array'],
            'offer.type' => ['nullable', Rule::in(['counter_offer', 'message'])],
            'offer.unit_price' => ['nullable', 'integer', 'min:1'],
            'offer.quantity' => ['nullable', 'integer', 'min:1'],
            'offer.delivery_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'offer.payment_terms' => ['nullable', 'string', 'max:255'],
            'offer.incoterm' => ['nullable', 'string', 'max:8'],
            'offer.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $negotiation = $this->negotiations->open($request->user(), $quote, $validated);
        $negotiation->load(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.trades.rfq.max_items', 20))],
            'items.*.name' => ['required', 'string', 'max:180'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['required', 'integer', 'min:1'],
            'items.*.rfq_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.specs' => ['nullable', 'array'],
        ];
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeQuoteResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
