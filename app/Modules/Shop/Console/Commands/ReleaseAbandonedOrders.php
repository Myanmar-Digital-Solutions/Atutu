<?php

namespace App\Modules\Shop\Console\Commands;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Services\CheckoutService;
use Illuminate\Console\Command;
use Throwable;

class ReleaseAbandonedOrders extends Command
{
    protected $signature = 'shop:release-abandoned-orders {--limit=200}';

    protected $description = 'Cancel unpaid shop orders whose payment window expired and release reserved stock.';

    public function handle(CheckoutService $checkout): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $orders = Order::query()
            ->where('payment_status', Order::PAYMENT_UNPAID)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<=', now())
            ->whereNull('stock_released_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $expired = 0;

        foreach ($orders as $order) {
            try {
                if ($checkout->expire($order)) {
                    $expired++;
                }
            } catch (Throwable $exception) {
                $this->error("Order {$order->number}: {$exception->getMessage()}");
            }
        }

        $this->info("Released {$expired} abandoned shop order(s).");

        return self::SUCCESS;
    }
}
