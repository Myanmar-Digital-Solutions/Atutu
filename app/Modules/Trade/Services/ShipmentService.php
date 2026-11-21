<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeShipment;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shipment tracking for trade orders. Shipments record logistics state and
 * move the order between processing, shipped and delivered; they never touch
 * escrow or wallet balances.
 */
class ShipmentService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrder $order, array $attributes): TradeShipment
    {
        $this->assertSeller($actor, $order);

        $mode = (string) ($attributes['mode'] ?? TradeShipment::MODE_LAND);

        if (! in_array($mode, TradeShipment::MODES, true)) {
            throw ValidationException::withMessages([
                'mode' => ['Choose a valid shipping mode.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $order, $attributes, $mode): TradeShipment {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, [
                TradeOrder::STATUS_FUNDED,
                TradeOrder::STATUS_PROCESSING,
                TradeOrder::STATUS_READY_TO_SHIP,
                TradeOrder::STATUS_SHIPPED,
            ], true)) {
                throw ValidationException::withMessages([
                    'order' => ['Shipments can only be booked for a funded order.'],
                ]);
            }

            $shipment = $order->shipments()->create([
                'carrier' => $attributes['carrier'] ?? null,
                'mode' => $mode,
                'tracking_number' => $attributes['tracking_number'] ?? null,
                'booking_no' => $attributes['booking_no'] ?? null,
                'container_no' => $attributes['container_no'] ?? null,
                'port_of_loading' => $attributes['port_of_loading'] ?? null,
                'port_of_discharge' => $attributes['port_of_discharge'] ?? null,
                'etd' => $attributes['etd'] ?? null,
                'eta' => $attributes['eta'] ?? null,
                'status' => TradeShipment::STATUS_BOOKED,
                'created_by' => $actor->id,
            ]);

            $order->forceFill(['shipping_method' => $mode])->save();

            $this->audit->record($shipment, 'shipment.created', $actor, $this->sellerOrgId($order), null, $shipment->status, null, [
                'order_id' => $order->id,
            ]);

            $this->notifications->notifyMany(
                $this->buyerUserIds($order),
                'trade.shipment_created',
                'Shipment booked',
                'A shipment was booked for order '.$order->number.'.',
                ['trade_order_id' => $order->id, 'trade_shipment_id' => $shipment->id],
            );

            return $shipment->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeShipment $shipment, array $attributes): TradeShipment
    {
        $shipment->loadMissing('order');
        $this->assertSeller($actor, $shipment->order);

        if ($shipment->status === TradeShipment::STATUS_DELIVERED) {
            throw ValidationException::withMessages([
                'shipment' => ['A delivered shipment can no longer be edited.'],
            ]);
        }

        $allowed = ['carrier', 'tracking_number', 'booking_no', 'container_no', 'port_of_loading', 'port_of_discharge', 'etd', 'eta', 'exception_note'];

        $shipment->fill(array_intersect_key($attributes, array_flip($allowed)))->save();

        $this->audit->record($shipment, 'shipment.updated', $actor, $this->sellerOrgId($shipment->order));

        return $shipment->refresh();
    }

    public function updateStatus(User $actor, TradeShipment $shipment, string $status, ?string $note = null): TradeShipment
    {
        $shipment->loadMissing('order');
        $this->assertSeller($actor, $shipment->order);

        if (! in_array($status, TradeShipment::STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Unknown shipment status.'],
            ]);
        }

        if ($status === $shipment->status) {
            throw ValidationException::withMessages([
                'status' => ['The shipment already has that status.'],
            ]);
        }

        if ($shipment->status === TradeShipment::STATUS_DELIVERED) {
            throw ValidationException::withMessages([
                'shipment' => ['A delivered shipment can no longer change status.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $shipment, $status, $note): TradeShipment {
            $shipment = TradeShipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();
            $order = TradeOrder::query()->whereKey($shipment->order_id)->lockForUpdate()->firstOrFail();

            $from = $shipment->status;

            $attributes = ['status' => $status];

            if ($status === TradeShipment::STATUS_IN_TRANSIT) {
                $attributes['actual_departure_at'] = $shipment->actual_departure_at ?? now();
            }

            if ($status === TradeShipment::STATUS_ARRIVED || $status === TradeShipment::STATUS_DELIVERED) {
                $attributes['actual_arrival_at'] = $shipment->actual_arrival_at ?? now();
            }

            if ($status === TradeShipment::STATUS_EXCEPTION) {
                $attributes['exception_note'] = $note;
            }

            $shipment->forceFill($attributes)->save();

            $orderFrom = $order->status;

            if ($status === TradeShipment::STATUS_IN_TRANSIT
                && in_array($order->status, [TradeOrder::STATUS_FUNDED, TradeOrder::STATUS_PROCESSING, TradeOrder::STATUS_READY_TO_SHIP], true)) {
                $order->forceFill([
                    'status' => TradeOrder::STATUS_SHIPPED,
                    'shipped_at' => now(),
                ])->save();
            }

            if ($status === TradeShipment::STATUS_DELIVERED && $order->status === TradeOrder::STATUS_SHIPPED) {
                $order->forceFill([
                    'status' => TradeOrder::STATUS_DELIVERED,
                    'delivered_at' => now(),
                ])->save();
            }

            $this->audit->record($shipment, 'shipment.status_changed', $actor, $this->sellerOrgId($order), $from, $status, $note, [
                'order_id' => $order->id,
            ]);

            if ($order->status !== $orderFrom) {
                $this->audit->record($order, 'order.shipment_'.$status, $actor, $this->sellerOrgId($order), $orderFrom, $order->status);
            }

            $this->notifications->notifyMany(
                $this->buyerUserIds($order),
                'trade.shipment_updated',
                'Shipment '.str_replace('_', ' ', $status),
                'Shipment for order '.$order->number.' is now '.str_replace('_', ' ', $status).'.',
                ['trade_order_id' => $order->id, 'trade_shipment_id' => $shipment->id],
            );

            return $shipment->refresh();
        });
    }

    private function assertSeller(User $actor, TradeOrder $order): void
    {
        $isSeller = (int) $order->seller_user_id === (int) $actor->id
            || ($order->seller_org_id !== null && $this->access->canSell($actor, $order->sellerOrg));

        abort_if(! $isSeller && ! $this->access->isAdmin($actor), 403, 'Only the seller can manage shipments.');
    }

    private function sellerOrgId(TradeOrder $order): ?int
    {
        return $order->seller_org_id === null ? null : (int) $order->seller_org_id;
    }

    /**
     * @return Collection<int, int>
     */
    private function buyerUserIds(TradeOrder $order): Collection
    {
        $ids = collect([(int) $order->buyer_user_id]);

        if ($order->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->buyer_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }
}
