<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestaurantOrderService
{
    public function __construct(
        private readonly FulfillmentService $fulfillments,
        private readonly CheckoutService $checkout,
    ) {}

    /**
     * Paid orders waiting in the kitchen, newest last so the queue reads in
     * arrival order.
     */
    public function queue(Vendor $vendor, array $filters = []): LengthAwarePaginator
    {
        $statuses = $filters['statuses'] ?? [
            VendorShipment::STATUS_PENDING,
            VendorShipment::STATUS_ACCEPTED,
            VendorShipment::STATUS_PREPARING,
            VendorShipment::STATUS_READY,
        ];

        return VendorShipment::query()
            ->with(['order.items', 'order.user:id,name,phone'])
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', $statuses)
            ->whereHas('order', fn ($query) => $query->where('payment_status', Order::PAYMENT_PAID))
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @return array<string, int>
     */
    public function counts(Vendor $vendor): array
    {
        $rows = VendorShipment::query()
            ->where('vendor_id', $vendor->id)
            ->whereHas('order', fn ($query) => $query->where('payment_status', Order::PAYMENT_PAID))
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $count = fn (string $status): int => (int) ($rows[$status] ?? 0);

        return [
            'pending' => $count(VendorShipment::STATUS_PENDING),
            'accepted' => $count(VendorShipment::STATUS_ACCEPTED),
            'preparing' => $count(VendorShipment::STATUS_PREPARING),
            'ready' => $count(VendorShipment::STATUS_READY),
            'completed_today' => $this->completedToday($vendor),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function transition(Order $order, Vendor $vendor, array $data, User $actor): VendorShipment
    {
        $this->assertRestaurantOrder($order, $vendor);

        return $this->fulfillments->updateForVendor($order, $vendor, $data, $actor);
    }

    public function reject(Order $order, Vendor $vendor, string $reason, User $actor): Order
    {
        $this->assertRestaurantOrder($order, $vendor);

        $shipment = VendorShipment::query()
            ->where('order_id', $order->id)
            ->where('vendor_id', $vendor->id)
            ->firstOrFail();

        if (! $shipment->canMoveRestaurantTo(VendorShipment::STATUS_REJECTED)) {
            throw ValidationException::withMessages([
                'status' => ['This order can no longer be rejected.'],
            ]);
        }

        if ($order->payment_status !== Order::PAYMENT_PAID) {
            throw ValidationException::withMessages([
                'status' => ['Only paid orders can be rejected.'],
            ]);
        }

        DB::transaction(function () use ($shipment, $reason): void {
            $shipment->forceFill([
                'status' => VendorShipment::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'rejected_at' => now(),
            ])->save();
        });

        return $this->checkout->cancelByVendor($order, $actor, $reason);
    }

    private function assertRestaurantOrder(Order $order, Vendor $vendor): void
    {
        if (! $vendor->isRestaurant()) {
            throw ValidationException::withMessages([
                'status' => ['This shop does not use the restaurant queue.'],
            ]);
        }

        $belongs = $order->items()->where('vendor_id', $vendor->id)->exists();

        if (! $belongs) {
            abort(404);
        }
    }

    private function completedToday(Vendor $vendor): int
    {
        return VendorShipment::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', VendorShipment::STATUS_COMPLETED)
            ->whereDate('completed_at', now()->toDateString())
            ->count();
    }
}
