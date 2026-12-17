<?php

namespace App\Modules\Shop\Services;

use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FulfillmentService
{
    private const ORDER_RANK = [
        Order::STATUS_PENDING => 0,
        Order::STATUS_PROCESSING => 1,
        Order::STATUS_SHIPPED => 2,
        Order::STATUS_COMPLETED => 3,
    ];

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PlatformEventBus $events,
    ) {}

    public function createForOrder(Order $order): void
    {
        $vendorIds = OrderItem::query()
            ->where('order_id', $order->id)
            ->where('product_type', Product::TYPE_PHYSICAL)
            ->whereNotNull('vendor_id')
            ->distinct()
            ->pluck('vendor_id');

        foreach ($vendorIds as $vendorId) {
            VendorShipment::query()->firstOrCreate(
                ['order_id' => $order->id, 'vendor_id' => $vendorId],
                ['status' => VendorShipment::STATUS_PENDING],
            );
        }
    }

    public function markPaid(Order $order): void
    {
        $this->events->publish('shop.order.paid', [
            'order_id' => (int) $order->id,
            'order_number' => $order->number,
            'buyer_id' => (int) $order->user_id,
            'status' => $order->status,
            'fulfillment_type' => $order->fulfillment_type,
            'total' => (int) $order->total,
            'currency' => $order->currency,
            'vendor_ids' => OrderItem::query()
                ->where('order_id', $order->id)
                ->whereNotNull('vendor_id')
                ->distinct()
                ->pluck('vendor_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all(),
        ], $order->user, 'shop');

        $hasDigitalItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereIn('product_type', [Product::TYPE_MUSIC, Product::TYPE_EBOOK])
            ->exists();

        $hasPhysicalItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->where('product_type', Product::TYPE_PHYSICAL)
            ->exists();

        if (! $hasPhysicalItems) {
            if (in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true)) {
                $order->forceFill(['status' => Order::STATUS_COMPLETED])->save();

                $order->events()->create([
                    'status' => Order::STATUS_COMPLETED,
                    'note' => 'Digital items delivered',
                    'actor_id' => null,
                    'created_at' => now(),
                ]);
            }

            $this->notifications->notify(
                $order->user_id,
                'order.digital_ready',
                'Your digital purchase is ready',
                'Open your library to stream or download the items in order '.$order->number.'.',
                ['order_id' => $order->id],
            );

            return;
        }

        // Restaurant shipments go through the kitchen flow and stay pending
        // until the restaurant accepts them.
        $shopVendorIds = Vendor::query()
            ->where('vendor_type', '!=', Vendor::TYPE_RESTAURANT)
            ->pluck('id');

        VendorShipment::query()
            ->where('order_id', $order->id)
            ->whereIn('vendor_id', $shopVendorIds)
            ->where('status', VendorShipment::STATUS_PENDING)
            ->update(['status' => VendorShipment::STATUS_PROCESSING, 'updated_at' => now()]);

        if ($hasDigitalItems) {
            $this->notifications->notify(
                $order->user_id,
                'order.digital_ready',
                'Your digital items are ready',
                'The digital items in order '.$order->number.' can be streamed or downloaded now.',
                ['order_id' => $order->id],
            );
        }
    }

    public function cancelForOrder(Order $order): void
    {
        VendorShipment::query()
            ->where('order_id', $order->id)
            ->whereNotIn('status', [
                VendorShipment::STATUS_COMPLETED,
                VendorShipment::STATUS_CANCELLED,
                VendorShipment::STATUS_REJECTED,
            ])
            ->update(['status' => VendorShipment::STATUS_CANCELLED, 'updated_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateForVendor(Order $order, Vendor $vendor, array $data, User $actor): VendorShipment
    {
        if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
            throw ValidationException::withMessages([
                'status' => ['This order is closed and cannot be fulfilled.'],
            ]);
        }

        if ($order->payment_status !== Order::PAYMENT_PAID) {
            throw ValidationException::withMessages([
                'status' => ['Only paid orders can be fulfilled.'],
            ]);
        }

        $shipment = VendorShipment::query()->firstOrCreate(
            ['order_id' => $order->id, 'vendor_id' => $vendor->id],
            ['status' => VendorShipment::STATUS_PENDING],
        );

        $status = (string) $data['status'];
        $isRestaurant = $vendor->isRestaurant();

        if ($isRestaurant && $status === VendorShipment::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'status' => ['Use the restaurant rejection endpoint to reject this order.'],
            ]);
        }

        $allowed = $isRestaurant
            ? $shipment->canMoveRestaurantTo($status)
            : $shipment->canMoveTo($status);

        if (! $allowed) {
            $message = 'This order cannot move from '.$shipment->status.' to '.$status;

            throw ValidationException::withMessages([
                'status' => [$message],
            ]);
        }

        $shipment->status = $status;

        foreach (['carrier', 'tracking_number', 'note'] as $field) {
            if (array_key_exists($field, $data)) {
                $shipment->{$field} = $data[$field] === null || $data[$field] === ''
                    ? null
                    : trim((string) $data[$field]);
            }
        }

        if ($status === VendorShipment::STATUS_SHIPPED && $shipment->shipped_at === null) {
            $shipment->shipped_at = now();
        }

        if ($status === VendorShipment::STATUS_COMPLETED) {
            $shipment->shipped_at ??= now();
            $shipment->completed_at = now();
        }

        if ($isRestaurant) {
            match ($status) {
                VendorShipment::STATUS_ACCEPTED => $shipment->accepted_at ??= now(),
                VendorShipment::STATUS_PREPARING => $shipment->preparing_at ??= now(),
                VendorShipment::STATUS_READY => $shipment->ready_at ??= now(),
                default => null,
            };
        }

        $shipment->save();

        $this->notifyBuyer($order, $vendor, $shipment);
        $this->syncOrderStatus($order, $vendor, $shipment, $actor);

        return $shipment->refresh();
    }

    /**
     * Mirror an administrator's direct order status change onto its shipments.
     */
    public function syncFromOrderStatus(Order $order, string $status): void
    {
        $now = now();

        match ($status) {
            Order::STATUS_PROCESSING => VendorShipment::query()
                ->where('order_id', $order->id)
                ->where('status', VendorShipment::STATUS_PENDING)
                ->update(['status' => VendorShipment::STATUS_PROCESSING, 'updated_at' => $now]),
            Order::STATUS_SHIPPED => VendorShipment::query()
                ->where('order_id', $order->id)
                ->whereIn('status', [VendorShipment::STATUS_PENDING, VendorShipment::STATUS_PROCESSING])
                ->update([
                    'status' => VendorShipment::STATUS_SHIPPED,
                    'shipped_at' => $now,
                    'updated_at' => $now,
                ]),
            Order::STATUS_COMPLETED => VendorShipment::query()
                ->where('order_id', $order->id)
                ->whereNotIn('status', [VendorShipment::STATUS_CANCELLED])
                ->update([
                    'status' => VendorShipment::STATUS_COMPLETED,
                    'shipped_at' => $now,
                    'completed_at' => $now,
                    'updated_at' => $now,
                ]),
            default => null,
        };
    }

    /**
     * @return Collection<int, VendorShipment>
     */
    public function shipmentsFor(Order $order): Collection
    {
        return VendorShipment::query()
            ->with('vendor')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
    }

    private function syncOrderStatus(
        Order $order,
        Vendor $vendor,
        VendorShipment $shipment,
        User $actor,
    ): void {
        // Platform-owned items are handled by admins, so mixed orders keep the
        // administrator's status until every item belongs to a shop.
        $hasPlatformItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNull('vendor_id')
            ->exists();

        if ($hasPlatformItems) {
            return;
        }

        $shipments = VendorShipment::query()
            ->where('order_id', $order->id)
            ->get();

        if ($shipments->isEmpty()) {
            return;
        }

        $next = match (true) {
            $shipments->every(fn (VendorShipment $row): bool => $row->status === VendorShipment::STATUS_COMPLETED) => Order::STATUS_COMPLETED,
            $shipments->every(fn (VendorShipment $row): bool => in_array($row->status, [VendorShipment::STATUS_SHIPPED, VendorShipment::STATUS_COMPLETED], true)) => Order::STATUS_SHIPPED,
            $shipments->contains(fn (VendorShipment $row): bool => in_array($row->status, [VendorShipment::STATUS_PROCESSING, VendorShipment::STATUS_SHIPPED, VendorShipment::STATUS_COMPLETED], true)) => Order::STATUS_PROCESSING,
            default => Order::STATUS_PENDING,
        };

        $currentRank = self::ORDER_RANK[$order->status] ?? -1;
        $nextRank = self::ORDER_RANK[$next] ?? -1;

        if ($nextRank <= $currentRank) {
            return;
        }

        $order->forceFill(['status' => $next])->save();

        $note = $vendor->name.' marked their items as '.$shipment->status;

        if ($shipment->carrier !== null || $shipment->tracking_number !== null) {
            $note .= ' ('.trim(($shipment->carrier ?? '').' '.($shipment->tracking_number ?? '')).')';
        }

        $order->events()->create([
            'status' => $next,
            'note' => $note,
            'actor_id' => $actor->id,
            'created_at' => now(),
        ]);
    }

    private function notifyBuyer(Order $order, Vendor $vendor, VendorShipment $shipment): void
    {
        $kitchenMessage = match ($shipment->status) {
            VendorShipment::STATUS_ACCEPTED => $vendor->name.' has accepted order '.$order->number.'.',
            VendorShipment::STATUS_PREPARING => $vendor->name.' is preparing order '.$order->number.'.',
            VendorShipment::STATUS_READY => 'Order '.$order->number.' is ready at '.$vendor->name.'.',
            default => null,
        };

        $label = match ($shipment->status) {
            VendorShipment::STATUS_PROCESSING => 'is preparing',
            VendorShipment::STATUS_SHIPPED => 'has shipped',
            VendorShipment::STATUS_COMPLETED => 'has completed',
            default => null,
        };

        $body = $kitchenMessage
            ?? ($label === null
                ? $vendor->name.' updated your items for order '.$order->number.'.'
                : $vendor->name.' '.$label.' your items for order '.$order->number.'.');

        if ($shipment->tracking_number !== null) {
            $body .= ' Tracking: '.trim(($shipment->carrier ?? '').' '.$shipment->tracking_number);
        }

        $this->notifications->notify(
            $order->user_id,
            'order.fulfillment',
            'Order '.$order->number.' update',
            $body,
            [
                'order_id' => $order->id,
                'vendor_id' => $vendor->id,
                'status' => $shipment->status,
                'carrier' => $shipment->carrier,
                'tracking_number' => $shipment->tracking_number,
            ],
        );
    }
}
