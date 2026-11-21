<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;

class ShopOrderAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'shop';
    }

    public function label(): string
    {
        return 'Shop';
    }

    public function listFor(User $user): array
    {
        return Order::query()
            ->with('items')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (Order $order) => $this->toDocument($order, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $order = Order::query()
            ->with('items')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $order === null ? null : $this->toDocument($order, $user);
    }

    private function toDocument(Order $order, User $user): InvoiceDocument
    {
        $items = $order->items->map(fn ($item) => $this->item(
            label: (string) $item->name.($item->variant_name ? ' · '.$item->variant_name : ''),
            amount: (int) $item->line_total,
            quantity: (int) $item->quantity,
            unitAmount: (int) $item->unit_price,
        ))->all();

        if ($items === []) {
            $items = [$this->item('Shop order', (int) $order->total)];
        }

        $status = match (true) {
            $order->payment_status === Order::PAYMENT_PAID => 'paid',
            $order->payment_status === Order::PAYMENT_REFUNDED => 'refunded',
            $order->status === Order::STATUS_CANCELLED => 'cancelled',
            default => 'pending',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $order->id,
            number: (string) $order->number,
            status: $status,
            title: 'Shop order '.$order->number,
            description: $order->items->count().' item'.($order->items->count() === 1 ? '' : 's'),
            issuedAt: $this->iso($order->placed_at ?? $order->created_at),
            paidAt: $this->iso($order->paid_at),
            subtotal: (int) $order->subtotal,
            discount: (int) $order->discount_total,
            fee: (int) $order->shipping_fee,
            total: (int) $order->total,
            currency: (string) $order->currency,
            items: $items,
            user: $user,
            meta: [
                'order_status' => $order->status,
                'payment_status' => $order->payment_status,
                'fulfillment_type' => $order->fulfillment_type,
                'coupon_code' => $order->coupon_code,
            ],
        );
    }
}
