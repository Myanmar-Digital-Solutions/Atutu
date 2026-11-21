<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeNegotiationResource;
use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeNegotiationOffer;
use App\Modules\Trade\Services\NegotiationService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeNegotiationController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly NegotiationService $negotiations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeNegotiation::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeNegotiation::query()
            ->with(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg'])
            ->where(function ($query) use ($request, $organizationIds): void {
                if ($organizationIds->isNotEmpty()) {
                    $query->whereIn('buyer_org_id', $organizationIds->all())
                        ->orWhereIn('supplier_org_id', $organizationIds->all());
                }

                $query->orWhereHas('rfq', fn ($inner) => $inner->where('buyer_user_id', $request->user()->id));
            })
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        return $this->paginated($request, $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30))));
    }

    public function show(Request $request, TradeNegotiation $negotiation): JsonResponse
    {
        $this->assertParticipant($request, $negotiation);

        $negotiation->load(['offers.user', 'quote.items', 'rfq', 'buyerOrg.supplierProfile', 'supplierOrg.supplierProfile']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
        ]);
    }

    public function addOffer(Request $request, TradeNegotiation $negotiation): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(['counter_offer', 'message'])],
            'unit_price' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'incoterm' => ['nullable', 'string', 'max:8'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $offer = $this->negotiations->addOffer($request->user(), $negotiation, $validated);
        $negotiation->load(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
            'offer' => [
                'id' => $offer->id,
                'side' => $offer->side,
                'type' => $offer->type,
                'status' => $offer->status,
            ],
        ], 201);
    }

    public function acceptOffer(
        Request $request,
        TradeNegotiation $negotiation,
        TradeNegotiationOffer $offer,
    ): JsonResponse {
        $negotiation = $this->negotiations->accept($request->user(), $negotiation, $offer);
        $negotiation->load(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
        ]);
    }

    public function declineOffer(
        Request $request,
        TradeNegotiation $negotiation,
        TradeNegotiationOffer $offer,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $negotiation = $this->negotiations->decline($request->user(), $negotiation, $offer, $validated['reason'] ?? null);
        $negotiation->load(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
        ]);
    }

    public function close(Request $request, TradeNegotiation $negotiation): JsonResponse
    {
        $negotiation = $this->negotiations->close($request->user(), $negotiation);
        $negotiation->load(['offers.user', 'quote', 'rfq', 'buyerOrg', 'supplierOrg']);

        return response()->json([
            'data' => (new TradeNegotiationResource($negotiation))->resolve($request),
        ]);
    }

    private function assertParticipant(Request $request, TradeNegotiation $negotiation): void
    {
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $isParticipant = ($negotiation->buyer_org_id !== null && $organizationIds->contains((int) $negotiation->buyer_org_id))
            || ($negotiation->supplier_org_id !== null && $organizationIds->contains((int) $negotiation->supplier_org_id))
            || $negotiation->rfq()->where('buyer_user_id', $request->user()->id)->exists();

        abort_if(! $isParticipant, 403, 'You cannot view this negotiation.');
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeNegotiationResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
