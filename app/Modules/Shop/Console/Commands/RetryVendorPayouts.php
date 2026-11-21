<?php

namespace App\Modules\Shop\Console\Commands;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\OrderItemRoyaltySplit;
use App\Modules\Shop\Services\VendorEarningsService;
use Illuminate\Console\Command;
use Throwable;

class RetryVendorPayouts extends Command
{
    protected $signature = 'shop:retry-vendor-payouts {--limit=100}';

    protected $description = 'Retry vendor payouts that failed to credit, and reversals that failed to debit.';

    public function handle(VendorEarningsService $earnings): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $toCredit = Order::query()
            ->where('payment_status', Order::PAYMENT_PAID)
            ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where(fn ($query) => $query
                ->whereHas('items', fn ($query) => $query
                    ->where(fn ($query) => $query
                        ->whereNotNull('vendor_id')
                        ->orWhereNotNull('contributor_id'))
                    ->where('payout_status', OrderItem::PAYOUT_PENDING))
                ->orWhereHas('royaltySplits', fn ($query) => $query
                    ->where('status', OrderItemRoyaltySplit::STATUS_PENDING)))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $toReverse = Order::query()
            ->whereIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where(fn ($query) => $query
                ->whereHas('items', fn ($query) => $query
                    ->where(fn ($query) => $query
                        ->whereNotNull('vendor_id')
                        ->orWhereNotNull('contributor_id'))
                    ->where('payout_status', OrderItem::PAYOUT_CREDITED))
                ->orWhereHas('royaltySplits', fn ($query) => $query
                    ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $credited = 0;
        $reversed = 0;

        foreach ($toCredit as $order) {
            try {
                $earnings->creditForOrder($order);
                $credited++;
            } catch (Throwable $exception) {
                $this->error("Order {$order->number} credit retry: {$exception->getMessage()}");
            }
        }

        foreach ($toReverse as $order) {
            try {
                $earnings->reverseForOrder($order, 'Order cancelled');
                $reversed++;
            } catch (Throwable $exception) {
                $this->error("Order {$order->number} reversal retry: {$exception->getMessage()}");
            }
        }

        $this->info("Retried {$credited} payout(s) and {$reversed} reversal(s).");

        return self::SUCCESS;
    }
}