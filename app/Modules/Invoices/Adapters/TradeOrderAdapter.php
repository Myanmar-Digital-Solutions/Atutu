<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Users\Models\User;

class TradeOrderAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'trade';
    }

    public function label(): string
    {
        return 'Trade';
    }

    public function listFor(User $user): array
    {
        return TradeOrder::query()
            ->with(['items', 'buyer', 'seller'])
            ->where(fn ($query) => $query->where('buyer_user_id', $user->id)->orWhere('seller_user_id', $user->id))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (TradeOrder $order) => $this->toDocument($order, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $order = TradeOrder::query()
            ->with(['items', 'buyer', 'seller'])
            ->whereKey((int) $id)
            ->where(fn ($query) => $query->where('buyer_user_id', $user->id)->orWhere('seller_user_id', $user->id))
            ->first();

        return $order === null ? null : $this->toDocument($order, $user);
    }

    private function toDocument(TradeOrder $order, User $user): InvoiceDocument
    {
        $isBuyer = (int) $order->buyer_user_id === (int) $user->id;
        $counterparty = $isBuyer ? $order->seller : $order->buyer;

        $items = $order->items->map(fn ($item) => $this->item(
            label: (string) $item->name,
            amount: (int) $item->line_total,
            quantity: (int) $item->quantity,
            unitAmount: (int) $item->unit_price,
        ))->all();

        if ($items === []) {
            $items = [$this->item('Trade order', (int) $order->total)];
        }

        $status = match (true) {
            $order->payment_status === TradeOrder::PAYMENT_REFUNDED => 'refunded',
            $order->status === TradeOrder::STATUS_CANCELLED => 'cancelled',
            $order->status === TradeOrder::STATUS_DISPUTED => 'disputed',
            in_array($order->payment_status, [TradeOrder::PAYMENT_FUNDED, TradeOrder::PAYMENT_RELEASED, TradeOrder::PAYMENT_EXTERNAL], true) => 'paid',
            default => 'pending',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $order->id,
            number: (string) $order->number,
            status: $status,
            title: 'Trade order '.$order->number,
            description: trim(implode(' · ', array_filter([$order->mode, $order->destination_city, $order->destination_country]))),
            issuedAt: $this->iso($order->placed_at ?? $order->created_at),
            paidAt: $this->iso($order->funded_at ?? $order->completed_at),
            subtotal: (int) $order->subtotal,
            discount: (int) $order->discount_total,
            fee: (int) $order->shipping_fee + (int) $order->insurance_fee + (int) $order->inspection_fee,
            total: (int) $order->total,
            currency: (string) $order->currency,
            items: $items,
            user: $user,
            counterparty: ['name' => $counterparty?->name],
            meta: [
                'role' => $isBuyer ? 'buyer' : 'seller',
                'order_status' => $order->status,
                'payment_status' => $order->payment_status,
                'escrow_status' => $order->escrow_status,
            ],
        );
    }
}
