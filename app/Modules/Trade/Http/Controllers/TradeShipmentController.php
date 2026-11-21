<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeShipmentResource;
use App\Modules\Trade\Models\TradeShipment;
use App\Modules\Trade\Services\ShipmentService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeShipmentController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly ShipmentService $shipments,
    ) {}

    public function show(Request $request, TradeShipment $shipment): JsonResponse
    {
        $shipment->loadMissing('order');
        $this->access->assertCanViewOrder($request->user(), $shipment->order);

        return response()->json([
            'data' => (new TradeShipmentResource($shipment))->resolve($request),
        ]);
    }

    public function update(Request $request, TradeShipment $shipment): JsonResponse
    {
        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'booking_no' => ['nullable', 'string', 'max:120'],
            'container_no' => ['nullable', 'string', 'max:120'],
            'port_of_loading' => ['nullable', 'string', 'max:120'],
            'port_of_discharge' => ['nullable', 'string', 'max:120'],
            'etd' => ['nullable', 'date'],
            'eta' => ['nullable', 'date'],
            'exception_note' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = $this->shipments->update($request->user(), $shipment, $validated);

        return response()->json([
            'data' => (new TradeShipmentResource($shipment))->resolve($request),
        ]);
    }

    public function updateStatus(Request $request, TradeShipment $shipment): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(TradeShipment::STATUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = $this->shipments->updateStatus(
            $request->user(),
            $shipment,
            $validated['status'],
            $validated['note'] ?? null,
        );

        return response()->json([
            'data' => (new TradeShipmentResource($shipment))->resolve($request),
        ]);
    }
}
