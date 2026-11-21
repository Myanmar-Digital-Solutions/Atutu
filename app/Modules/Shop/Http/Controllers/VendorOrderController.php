<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\FulfillmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = Order::query()
            ->whereHas('items', fn ($query) => $query->where('vendor_id', $vendor->id))
            ->with([
                'items' => fn ($query) => $query->where('vendor_id', $vendor->id),
                'shipments',
            ])
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $orders = $query->limit($limit + 1)->get();
        $hasMore = $orders->count() > $limit;

        return response()->json([
            'data' => $orders
                ->take($limit)
                ->map(fn (Order $order) => $this->payload($order))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $vendor = $this->vendor($request);

        $order->load([
            'items' => fn ($query) => $query->where('vendor_id', $vendor->id),
            'shipments',
        ]);

        if ($order->items->isEmpty()) {
            abort(404);
        }

        return response()->json(['data' => $this->payload($order)]);
    }

    public function updateFulfillment(
        Request $request,
        Order $order,
        FulfillmentService $fulfillments,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);

        $order->load(['items' => fn ($query) => $query->where('vendor_id', $vendor->id)]);

        if ($order->items->isEmpty()) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in($vendor->isRestaurant()
                ? [
                    VendorShipment::STATUS_ACCEPTED,
                    VendorShipment::STATUS_PREPARING,
                    VendorShipment::STATUS_READY,
                    VendorShipment::STATUS_COMPLETED,
                ]
                : [
                    VendorShipment::STATUS_PROCESSING,
                    VendorShipment::STATUS_SHIPPED,
                    VendorShipment::STATUS_COMPLETED,
                ])],
            'carrier' => ['nullable', 'string', 'max:80'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = $fulfillments->updateForVendor($order, $vendor, $validated, $request->user());

        $audit->log('vendor.order.fulfilled', $request->user(), $order, [
            'vendor_id' => $vendor->id,
            'shipment_status' => $shipment->status,
            'tracking_number' => $shipment->tracking_number,
        ]);

        $order->refresh()->load([
            'items' => fn ($query) => $query->where('vendor_id', $vendor->id),
            'shipments',
        ]);

        return response()->json(['data' => $this->payload($order)]);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        return $vendor;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Order $order): array
    {
        $items = $order->items;
        $vendorId = (int) ($items->first()?->vendor_id ?? 0);
        $shipment = $order->relationLoaded('shipments')
            ? $order->shipments->firstWhere('vendor_id', $vendorId)
            : null;
        $shipping = collect($order->shipping_details ?? [])
            ->firstWhere('vendor_id', $vendorId);

        return [
            'id' => $order->id,
            'number' => $order->number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'currency' => $order->currency,
            'shipping_address' => $order->shipping_address,
            'shipping' => $shipping,
            'shipment' => $shipment === null ? null : [
                'status' => $shipment->status,
                'carrier' => $shipment->carrier,
                'tracking_number' => $shipment->tracking_number,
                'note' => $shipment->note,
                'shipped_at' => optional($shipment->shipped_at)->toIso8601String(),
                'completed_at' => optional($shipment->completed_at)->toIso8601String(),
                'accepted_at' => optional($shipment->accepted_at)->toIso8601String(),
                'preparing_at' => optional($shipment->preparing_at)->toIso8601String(),
                'ready_at' => optional($shipment->ready_at)->toIso8601String(),
                'rejected_at' => optional($shipment->rejected_at)->toIso8601String(),
                'rejection_reason' => $shipment->rejection_reason,
            ],
            'note' => $order->note,
            'vendor_subtotal' => (int) $items->sum('line_total'),
            'vendor_commission' => (int) $items->sum('commission_amount'),
            'vendor_earnings' => (int) $items->sum('vendor_amount'),
            'items' => $items
                ->map(fn (OrderItem $item) => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_type' => $item->product_type,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'unit_price' => $item->unit_price,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total,
                    'commission_amount' => $item->commission_amount,
                    'vendor_amount' => $item->vendor_amount,
                    'royalty_total' => (int) $item->royalty_total,
                    'payout_status' => $item->payout_status,
                ])
                ->values()
                ->all(),
            'placed_at' => optional($order->placed_at)->toIso8601String(),
            'paid_at' => optional($order->paid_at)->toIso8601String(),
        ];
    }
}
