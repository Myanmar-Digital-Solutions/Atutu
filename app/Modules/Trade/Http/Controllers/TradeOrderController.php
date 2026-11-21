<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeOrderResource;
use App\Modules\Trade\Http\Resources\TradeShipmentResource;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeShipment;
use App\Modules\Trade\Services\EscrowService;
use App\Modules\Trade\Services\OrderService;
use App\Modules\Trade\Services\ShipmentService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TradeOrderController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly OrderService $orders,
        private readonly EscrowService $escrow,
        private readonly ShipmentService $shipments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $organizationIds = $this->access->organizations($request->user())->pluck('id')->map(fn ($id) => (int) $id);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeOrder::STATUSES)],
            'role' => ['nullable', Rule::in(['buying', 'selling'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = TradeOrder::query()
            ->with(['buyerOrg', 'sellerOrg', 'quote', 'escrowHold'])
            ->where(function ($query) use ($userId, $organizationIds): void {
                $query->where('buyer_user_id', $userId)
                    ->orWhere('seller_user_id', $userId);

                if ($organizationIds->isNotEmpty()) {
                    $query->orWhereIn('buyer_org_id', $organizationIds->all())
                        ->orWhereIn('seller_org_id', $organizationIds->all());
                }
            })
            ->when(isset($validated['role']), function ($query) use ($validated, $userId, $organizationIds): void {
                if ($validated['role'] === 'buying') {
                    $query->where(function ($inner) use ($userId, $organizationIds): void {
                        $inner->where('buyer_user_id', $userId);

                        if ($organizationIds->isNotEmpty()) {
                            $inner->orWhereIn('buyer_org_id', $organizationIds->all());
                        }
                    });
                } else {
                    $query->where(function ($inner) use ($userId, $organizationIds): void {
                        $inner->where('seller_user_id', $userId);

                        if ($organizationIds->isNotEmpty()) {
                            $inner->orWhereIn('seller_org_id', $organizationIds->all());
                        }
                    });
                }
            })
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->latest('id');

        $paginator = $query->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return $this->paginated($request, $paginator);
    }

    public function show(Request $request, TradeOrder $order): JsonResponse
    {
        $this->access->assertCanViewOrder($request->user(), $order);

        return response()->json([
            'data' => (new TradeOrderResource($this->loadForResponse($order)))->resolve($request),
        ]);
    }

    public function approve(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->approve($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function cancel(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->orders->cancel($request->user(), $order, $validated['reason'] ?? null);

        return $this->respond($request, $order);
    }

    public function markProcessing(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->markProcessing($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function markReadyToShip(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->markReadyToShip($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function confirmDelivery(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->confirmDelivery($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function accept(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->accept($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function fundEscrow(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->escrow->fund($request->user(), $order, $validated['amount'] ?? null);

        return response()->json([
            'data' => (new TradeOrderResource($this->loadForResponse($result['order'])))->resolve($request),
            'wallet_transaction_id' => $result['transaction']->id,
        ]);
    }

    public function releaseEscrow(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'milestone_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $milestone = null;

        if (isset($validated['milestone_id'])) {
            $milestone = $order->milestones()->whereKey((int) $validated['milestone_id'])->first();

            if ($milestone === null) {
                throw ValidationException::withMessages([
                    'milestone_id' => ['That milestone does not belong to this order.'],
                ]);
            }
        }

        $result = $this->escrow->release($request->user(), $order, $validated['amount'] ?? null, $milestone);

        return response()->json([
            'data' => (new TradeOrderResource($this->loadForResponse($result['order'])))->resolve($request),
            'net' => $result['net'],
            'commission' => $result['commission'],
        ]);
    }

    public function refundEscrow(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->escrow->refund(
            $request->user(),
            $order,
            $validated['amount'] ?? null,
            false,
            $validated['reason'] ?? null,
        );

        return $this->respond($request, $order);
    }

    public function shipments(Request $request, TradeOrder $order): JsonResponse
    {
        $this->access->assertCanViewOrder($request->user(), $order);

        return response()->json([
            'data' => TradeShipmentResource::collection($order->shipments()->latest('id')->get())->resolve($request),
        ]);
    }

    public function storeShipment(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:120'],
            'mode' => ['nullable', Rule::in(TradeShipment::MODES)],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'booking_no' => ['nullable', 'string', 'max:120'],
            'container_no' => ['nullable', 'string', 'max:120'],
            'port_of_loading' => ['nullable', 'string', 'max:120'],
            'port_of_discharge' => ['nullable', 'string', 'max:120'],
            'etd' => ['nullable', 'date'],
            'eta' => ['nullable', 'date', 'after_or_equal:etd'],
        ]);

        $shipment = $this->shipments->create($request->user(), $order, $validated);

        return response()->json([
            'data' => (new TradeShipmentResource($shipment))->resolve($request),
        ], 201);
    }

    public function approveCounterparty(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->approveCounterparty($request->user(), $order);

        return $this->respond($request, $order);
    }

    public function recordTreasuryPayment(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'treasury_reference' => ['required', 'string', 'max:120'],
        ]);

        $order = $this->orders->recordTreasuryPayment($request->user(), $order, $validated['treasury_reference']);

        return $this->respond($request, $order);
    }

    public function recordGrn(Request $request, TradeOrder $order): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->orders->recordGrn($request->user(), $order, $validated['note'] ?? null);

        return $this->respond($request, $order);
    }

    public function complete(Request $request, TradeOrder $order): JsonResponse
    {
        $order = $this->orders->completeGovernment($request->user(), $order);

        return $this->respond($request, $order);
    }

    private function respond(Request $request, TradeOrder $order): JsonResponse
    {
        return response()->json([
            'data' => (new TradeOrderResource($this->loadForResponse($order)))->resolve($request),
        ]);
    }

    private function loadForResponse(TradeOrder $order): TradeOrder
    {
        return $order->load([
            'buyerOrg',
            'sellerOrg',
            'quote',
            'contract.buyerOrg',
            'contract.sellerOrg',
            'items',
            'milestones',
            'escrowHold.entries',
            'shipments',
            'disputes.order',
            'reviews',
            'tender',
            'tenderBid',
            'g2gAgreement',
        ]);
    }

    private function paginated(Request $request, $paginator): JsonResponse
    {
        return response()->json([
            'data' => TradeOrderResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
