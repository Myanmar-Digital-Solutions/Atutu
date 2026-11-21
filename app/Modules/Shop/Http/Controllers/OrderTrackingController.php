<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Models\VendorShipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderTrackingController extends Controller
{
    public function show(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            abort(404);
        }

        $order->load(['items', 'events', 'paymentMethod', 'shipments.vendor']);

        $returns = ShopReturnRequest::query()
            ->where('order_id', $order->id)
            ->with('items')
            ->orderByDesc('id')
            ->get();

        $window = max(0, (int) config('atutu.shop.return_window_days', 7));
        $anchor = $order->paid_at ?? $order->placed_at ?? $order->created_at;
        $deadline = $anchor?->copy()->addDays($window);
        $hasPhysical = $order->items->contains(
            fn ($item) => ($item->product_type ?? Product::TYPE_PHYSICAL) === Product::TYPE_PHYSICAL,
        );
        $returnable = $order->payment_status === Order::PAYMENT_PAID
            && ! in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)
            && $hasPhysical
            && ($window === 0 || $deadline === null || ! $deadline->isPast());

        return response()->json([
            'data' => [
                'order' => [
                    'id' => $order->id,
                    'number' => $order->number,
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'total' => (int) $order->total,
                    'currency' => $order->currency,
                    'placed_at' => optional($order->placed_at)->toIso8601String(),
                    'paid_at' => optional($order->paid_at)->toIso8601String(),
                    'cancelled_at' => optional($order->cancelled_at)->toIso8601String(),
                    'payment_method' => $order->paymentMethod === null ? null : [
                        'id' => $order->paymentMethod->id,
                        'label' => $order->paymentMethod->label(),
                    ],
                ],
                'timeline' => $order->events
                    ->sortBy('id')
                    ->map(fn ($event) => [
                        'id' => $event->id,
                        'status' => $event->status,
                        'note' => $event->note,
                        'created_at' => optional($event->created_at)->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
                'shipments' => $order->shipments
                    ->map(fn (VendorShipment $shipment) => [
                        'id' => $shipment->id,
                        'vendor_id' => $shipment->vendor_id,
                        'vendor_name' => $shipment->vendor?->name,
                        'status' => $shipment->status,
                        'carrier' => $shipment->carrier,
                        'tracking_number' => $shipment->tracking_number,
                        'note' => $shipment->note,
                        'shipped_at' => optional($shipment->shipped_at)->toIso8601String(),
                        'completed_at' => optional($shipment->completed_at)->toIso8601String(),
                        'kitchen' => $this->kitchenPayload($shipment),
                    ])
                    ->values()
                    ->all(),
                'returns' => $returns
                    ->map(fn (ShopReturnRequest $return) => [
                        'id' => $return->id,
                        'number' => $return->number,
                        'status' => $return->status,
                        'status_label' => $return->statusLabel(),
                        'refund_status' => $return->refund_status,
                        'refund_amount' => (int) $return->refund_amount,
                        'tracking_number' => $return->tracking_number,
                        'item_count' => (int) $return->items->sum('quantity'),
                        'requested_at' => optional($return->requested_at)->toIso8601String(),
                        'refunded_at' => optional($return->refunded_at)->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
                'can_cancel' => $order->canBeCancelled(),
                'can_request_return' => $returnable,
                'return_window_days' => $window,
                'return_window_ends_at' => $deadline?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Restaurant progress steps for the customer tracking screen.
     *
     * @return array<string, mixed>|null
     */
    private function kitchenPayload(VendorShipment $shipment): ?array
    {
        if ($shipment->vendor === null || ! $shipment->vendor->isRestaurant()) {
            return null;
        }

        $steps = [
            ['status' => VendorShipment::STATUS_PENDING, 'label' => 'Order placed', 'at' => $shipment->created_at],
            ['status' => VendorShipment::STATUS_ACCEPTED, 'label' => 'Restaurant accepted', 'at' => $shipment->accepted_at],
            ['status' => VendorShipment::STATUS_PREPARING, 'label' => 'Being prepared', 'at' => $shipment->preparing_at],
            ['status' => VendorShipment::STATUS_READY, 'label' => 'Ready', 'at' => $shipment->ready_at],
            ['status' => VendorShipment::STATUS_COMPLETED, 'label' => 'Completed', 'at' => $shipment->completed_at],
        ];

        $currentIndex = VendorShipment::RESTAURANT_FLOW[$shipment->status] ?? 0;
        $rejected = $shipment->status === VendorShipment::STATUS_REJECTED;

        if (! $rejected && $shipment->vendor->delivery_enabled !== false) {
            $anchor = $shipment->accepted_at ?? $shipment->preparing_at ?? $shipment->created_at;
            $steps[] = [
                'status' => 'delivery',
                'label' => 'Out for delivery',
                'at' => null,
            ];
            $eta = $anchor?->copy()->addMinutes($shipment->vendor->estimatedDeliveryMinutes());
        } elseif (! $rejected && $shipment->ready_at !== null) {
            $eta = $shipment->ready_at;
        } else {
            $eta = null;
        }

        return [
            'vendor_id' => $shipment->vendor_id,
            'vendor_name' => $shipment->vendor->name,
            'status' => $shipment->status,
            'current_step' => $rejected ? -1 : $currentIndex,
            'rejected' => $rejected,
            'rejection_reason' => $shipment->rejection_reason,
            'eta_at' => $rejected ? null : $eta?->toIso8601String(),
            'estimated_minutes' => $shipment->vendor->estimatedDeliveryMinutes(),
            'steps' => array_map(fn (array $step): array => [
                'status' => $step['status'],
                'label' => $step['label'],
                'at' => optional($step['at'])->toIso8601String(),
            ], $steps),
        ];
    }
}
