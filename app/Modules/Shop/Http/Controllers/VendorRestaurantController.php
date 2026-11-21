<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\RestaurantOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorRestaurantController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);

        return response()->json([
            'data' => $this->settingsPayload($vendor),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'vendor_type' => ['nullable', Rule::in(Vendor::TYPES)],
            'accepts_orders' => ['nullable', 'boolean'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'min_order_amount' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'pickup_enabled' => ['nullable', 'boolean'],
            'delivery_enabled' => ['nullable', 'boolean'],
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'delivery_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'cuisines' => ['nullable'],
            'delivery_note' => ['nullable', 'string', 'max:500'],
        ]);

        if (array_key_exists('vendor_type', $validated)) {
            $vendor->vendor_type = $validated['vendor_type'];
        }

        foreach ([
            'accepts_orders',
            'preparation_minutes',
            'min_order_amount',
            'pickup_enabled',
            'delivery_enabled',
            'shipping_fee',
            'free_shipping_threshold',
            'delivery_minutes',
            'delivery_note',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $vendor->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('cuisines', $validated)) {
            $vendor->cuisines = collect(
                is_array($validated['cuisines'])
                    ? $validated['cuisines']
                    : explode(',', (string) $validated['cuisines']),
            )
                ->map(fn ($cuisine): string => trim((string) $cuisine))
                ->filter()
                ->unique()
                ->take(10)
                ->values()
                ->all();
        }

        if ($vendor->pickup_enabled === false && $vendor->delivery_enabled === false) {
            throw ValidationException::withMessages([
                'pickup_enabled' => ['Enable pickup or delivery so customers can order.'],
            ]);
        }

        $vendor->save();

        $audit->log('vendor.restaurant_updated', $request->user(), $vendor, [
            'accepts_orders' => $vendor->accepts_orders,
            'preparation_minutes' => $vendor->preparation_minutes,
            'min_order_amount' => $vendor->min_order_amount,
        ]);

        return response()->json(['data' => $this->settingsPayload($vendor->refresh())]);
    }

    public function stats(Request $request, RestaurantOrderService $orders): JsonResponse
    {
        $vendor = $this->vendor($request);

        return response()->json([
            'data' => $orders->counts($vendor),
        ]);
    }

    public function queue(Request $request, RestaurantOrderService $orders): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(VendorShipment::RESTAURANT_FLOW))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = $orders->queue($vendor, [
            'statuses' => isset($validated['status']) ? [$validated['status']] : null,
            'per_page' => $validated['per_page'] ?? 20,
        ]);

        return response()->json([
            'data' => collect($page->items())
                ->map(fn (VendorShipment $shipment) => $this->queuePayload($shipment))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
            'counts' => $orders->counts($vendor),
        ]);
    }

    public function transition(
        Request $request,
        Order $order,
        RestaurantOrderService $orders,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                VendorShipment::STATUS_ACCEPTED,
                VendorShipment::STATUS_PREPARING,
                VendorShipment::STATUS_READY,
                VendorShipment::STATUS_COMPLETED,
            ])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = $orders->transition($order, $vendor, $validated, $request->user());

        $audit->log('vendor.restaurant.status', $request->user(), $order, [
            'vendor_id' => $vendor->id,
            'status' => $shipment->status,
        ]);

        $order->refresh()->load(['items', 'shipments']);
        $shipment->load('order.items', 'order.user:id,name,phone');

        return response()->json(['data' => $this->queuePayload($shipment)]);
    }

    public function reject(
        Request $request,
        Order $order,
        RestaurantOrderService $orders,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $orders->reject($order, $vendor, trim($validated['reason']), $request->user());

        $audit->log('vendor.restaurant.rejected', $request->user(), $order, [
            'vendor_id' => $vendor->id,
            'reason' => $validated['reason'],
        ]);

        return response()->json(['data' => ['status' => VendorShipment::STATUS_REJECTED]]);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if (! $vendor->isRestaurant()) {
            throw ValidationException::withMessages([
                'vendor_type' => ['Switch this seller to a restaurant account to use the kitchen queue.'],
            ]);
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your restaurant is suspended. Contact support.');
        }

        return $vendor;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Vendor $vendor): array
    {
        return [
            'vendor_type' => $vendor->vendor_type ?? Vendor::TYPE_SHOP,
            'is_restaurant' => $vendor->isRestaurant(),
            'accepts_orders' => $vendor->accepts_orders !== false,
            'preparation_minutes' => (int) ($vendor->preparation_minutes ?? 20),
            'min_order_amount' => (int) ($vendor->min_order_amount ?? 0),
            'pickup_enabled' => $vendor->pickup_enabled !== false,
            'delivery_enabled' => $vendor->delivery_enabled !== false,
            'shipping_fee' => $vendor->shipping_fee === null ? null : (int) $vendor->shipping_fee,
            'free_shipping_threshold' => $vendor->free_shipping_threshold === null
                ? null
                : (int) $vendor->free_shipping_threshold,
            'delivery_minutes' => $vendor->delivery_minutes === null ? null : (int) $vendor->delivery_minutes,
            'estimated_delivery_minutes' => $vendor->estimatedDeliveryMinutes(),
            'cuisines' => $vendor->cuisineList(),
            'is_featured' => (bool) $vendor->is_featured,
            'delivery_note' => $vendor->delivery_note,
            'menu_categories_count' => $vendor->menuCategories()->count(),
            'products_count' => $vendor->products()->where('is_active', true)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queuePayload(VendorShipment $shipment): array
    {
        $order = $shipment->order;
        $items = $order?->items ?? collect();
        $items = $items->where('vendor_id', $shipment->vendor_id)->values();

        return [
            'shipment_id' => $shipment->id,
            'order_id' => $order?->id,
            'number' => $order?->number,
            'status' => $shipment->status,
            'payment_status' => $order?->payment_status,
            'fulfillment_type' => $order?->fulfillment_type,
            'scheduled_for' => optional($order?->scheduled_for)->toIso8601String(),
            'contact_phone' => $order?->contact_phone,
            'shipping_address' => $order?->shipping_address,
            'note' => $order?->note,
            'customer' => $order?->user === null ? null : [
                'id' => $order->user->id,
                'name' => $order->user->name,
                'phone' => $order->user->phone,
            ],
            'items' => $items
                ->map(fn (OrderItem $item): array => [
                    'name' => $item->name,
                    'variant_name' => $item->variant_name,
                    'option_label' => collect($item->selectedOptions())->pluck('name')->filter()->implode(', '),
                    'options' => $item->selectedOptions(),
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (int) $item->unit_price,
                    'line_total' => (int) $item->line_total,
                ])
                ->all(),
            'subtotal' => (int) $items->sum('line_total'),
            'waiting_minutes' => $shipment->created_at === null
                ? 0
                : (int) $shipment->created_at->diffInMinutes(now()),
            'rejection_reason' => $shipment->rejection_reason,
            'accepted_at' => optional($shipment->accepted_at)->toIso8601String(),
            'preparing_at' => optional($shipment->preparing_at)->toIso8601String(),
            'ready_at' => optional($shipment->ready_at)->toIso8601String(),
            'completed_at' => optional($shipment->completed_at)->toIso8601String(),
            'placed_at' => optional($order?->placed_at)->toIso8601String(),
        ];
    }
}
