<?php

namespace App\Http\Controllers\Partner;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\RestaurantOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class KitchenController extends Controller
{
    public function index(Request $request, RestaurantOrderService $orders): View
    {
        $vendor = $this->vendor($request);
        $status = (string) $request->query('status', 'active');

        $statuses = $status === 'all'
            ? array_keys(VendorShipment::RESTAURANT_FLOW)
            : [VendorShipment::STATUS_PENDING, VendorShipment::STATUS_ACCEPTED, VendorShipment::STATUS_PREPARING, VendorShipment::STATUS_READY];

        if (array_key_exists($status, VendorShipment::RESTAURANT_FLOW)) {
            $statuses = [$status];
        }

        $page = $orders->queue($vendor, ['statuses' => $statuses, 'per_page' => 60]);

        $queue = collect($page->items())
            ->map(fn (VendorShipment $shipment) => $this->queuePayload($shipment))
            ->values();

        return view('partner.kitchen', [
            'restaurant' => $vendor,
            'queue' => $queue,
            'counts' => $orders->counts($vendor),
            'status' => $status,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function transition(Request $request, Order $order, RestaurantOrderService $orders, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                VendorShipment::STATUS_ACCEPTED,
                VendorShipment::STATUS_PREPARING,
                VendorShipment::STATUS_READY,
                VendorShipment::STATUS_COMPLETED,
            ])],
        ]);

        $orders->transition($order, $vendor, ['status' => $validated['status']], $request->user());

        $audit->log('partner.order_'.$validated['status'], $request->user(), $order, []);

        return back()->with('status', 'Order '.$order->number.' → '.ucfirst($validated['status']).'.');
    }

    public function reject(Request $request, Order $order, RestaurantOrderService $orders, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        if (! $vendor->accepts_orders) {
            throw ValidationException::withMessages([
                'status' => ['Reopen the kitchen before handling orders.'],
            ]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $orders->reject($order, $vendor, $validated['reason'], $request->user());

        $audit->log('partner.order_rejected', $request->user(), $order, ['reason' => $validated['reason']]);

        return back()->with('status', 'Order '.$order->number.' rejected and the customer refunded.');
    }

    public function vendor(Request $request): Vendor
    {
        $vendor = $request->attributes->get('restaurant');

        if ($vendor instanceof Vendor) {
            return $vendor;
        }

        $vendor = $request->user()?->vendor()->first();

        abort_unless($vendor instanceof Vendor, 403);

        return $vendor;
    }

    /**
     * @return array<string, mixed>
     */
    private function queuePayload(VendorShipment $shipment): array
    {
        $order = $shipment->order;
        $items = ($order?->items ?? collect())->where('vendor_id', $shipment->vendor_id)->values();

        return [
            'shipment_id' => $shipment->id,
            'order_id' => $order?->id,
            'number' => $order?->number,
            'status' => $shipment->status,
            'fulfillment_type' => $order?->fulfillment_type,
            'contact_phone' => $order?->contact_phone,
            'shipping_address' => $order?->shipping_address,
            'note' => $order?->note,
            'customer' => $order?->user === null ? null : [
                'name' => $order->user->name,
                'phone' => $order->user->phone,
            ],
            'items' => $items
                ->map(fn (OrderItem $item): array => [
                    'name' => $item->name,
                    'variant_name' => $item->variant_name,
                    'option_label' => collect($item->selectedOptions())->pluck('name')->filter()->implode(', '),
                    'quantity' => (int) $item->quantity,
                    'line_total' => (int) $item->line_total,
                ])
                ->all(),
            'subtotal' => (int) $items->sum('line_total'),
            'waiting_minutes' => $shipment->created_at === null
                ? 0
                : (int) $shipment->created_at->diffInMinutes(now()),
            'placed_at' => optional($order?->placed_at)->toIso8601String(),
        ];
    }
}
