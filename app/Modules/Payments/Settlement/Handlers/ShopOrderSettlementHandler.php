<?php

namespace App\Modules\Payments\Settlement\Handlers;

use App\Modules\Payments\Contracts\SettlementHandler;
use App\Modules\Payments\Models\Payment;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Services\CheckoutService;
use RuntimeException;

class ShopOrderSettlementHandler implements SettlementHandler
{
    public function __construct(private readonly CheckoutService $checkout) {}

    public function settle(Payment $payment): array
    {
        $order = $payment->subject;

        if (! $order instanceof Order) {
            throw new RuntimeException('The payment is not linked to a Shop order.');
        }

        $order = $this->checkout->markPaidFromGateway(
            $order,
            $payment,
            'Paid with '.ucfirst((string) $payment->gateway),
        );

        return [
            'order_id' => $order->id,
            'order_number' => $order->number,
            'vendor_payable' => (int) $order->items()->sum('vendor_earning'),
        ];
    }
}
