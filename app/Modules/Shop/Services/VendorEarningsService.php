<?php

namespace App\Modules\Shop\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\Log;

class VendorEarningsService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly RoyaltyService $royalties,
        private readonly ResellerService $resellers,
    ) {}

    public function creditForOrder(Order $order): void
    {
        $pending = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNotNull('vendor_id')
            ->where('payout_status', OrderItem::PAYOUT_PENDING)
            ->get();

        $platformFee = 0;

        foreach ($pending->groupBy('vendor_id') as $vendorId => $items) {
            $vendor = Vendor::query()->with('user')->find($vendorId);

            if ($vendor === null || $vendor->user === null) {
                OrderItem::query()->whereIn('id', $items->pluck('id'))->update([
                    'payout_status' => OrderItem::PAYOUT_REVERSED,
                ]);

                $this->royalties->reversePendingForItems($items->pluck('id')->all());

                continue;
            }

            $amount = (int) $items->sum('vendor_amount');

            if ($amount <= 0) {
                OrderItem::query()->whereIn('id', $items->pluck('id'))->update([
                    'payout_status' => OrderItem::PAYOUT_CREDITED,
                ]);

                $platformFee += (int) $items->sum('commission_amount');

                continue;
            }

            try {
                $this->wallets->credit(
                    $vendor->user,
                    $amount,
                    WalletTransaction::REASON_VENDOR_SALE,
                    $order,
                    'Sale earnings for '.$order->number,
                    ['order_id' => $order->id, 'vendor_id' => $vendor->id],
                );

                OrderItem::query()->whereIn('id', $items->pluck('id'))->update([
                    'payout_status' => OrderItem::PAYOUT_CREDITED,
                ]);

                $platformFee += (int) $items->sum('commission_amount');

                $this->notifications->notify(
                    $vendor->user,
                    'vendor.sale',
                    'New sale on '.$order->number,
                    'We added '.Money::format($amount, $order->currency).' to your wallet.',
                    ['order_id' => $order->id, 'amount' => $amount],
                );
            } catch (\Throwable $exception) {
                Log::warning('Vendor payout failed.', [
                    'order_id' => $order->id,
                    'vendor_id' => $vendor->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $contributorItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNull('vendor_id')
            ->whereNotNull('contributor_id')
            ->where('payout_status', OrderItem::PAYOUT_PENDING)
            ->get();

        if ($contributorItems->isNotEmpty()) {
            // Contributor books settle entirely through the platform fee plus
            // the royalty credits posted after this method.
            $platformFee += (int) $contributorItems->sum('commission_amount');

            OrderItem::query()->whereIn('id', $contributorItems->pluck('id'))->update([
                'payout_status' => OrderItem::PAYOUT_CREDITED,
            ]);
        }

        if ($platformFee > 0) {
            try {
                $this->wallets->recordPlatformFee(
                    $platformFee,
                    $order,
                    'Platform fee for '.$order->number,
                    ['order_id' => $order->id],
                );
            } catch (\Throwable $exception) {
                Log::warning('Platform fee posting failed.', [
                    'order_id' => $order->id,
                    'amount' => $platformFee,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->royalties->creditForOrder($order);

        // The commission was already carved out of each vendor payout above, so
        // paying the reseller here releases money the shop never received.
        $this->resellers->creditForOrder($order);
    }

    public function reverseForOrder(Order $order, string $reason): void
    {
        $credited = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNotNull('vendor_id')
            ->where('payout_status', OrderItem::PAYOUT_CREDITED)
            ->get();

        $platformFee = 0;

        foreach ($credited->groupBy('vendor_id') as $vendorId => $items) {
            $vendor = Vendor::query()->with('user')->find($vendorId);
            $amount = (int) $items->sum('vendor_amount');

            if ($vendor?->user !== null && $amount > 0) {
                try {
                    $this->wallets->debit(
                        $vendor->user,
                        $amount,
                        WalletTransaction::REASON_VENDOR_REVERSAL,
                        $order,
                        $reason.' for '.$order->number,
                        ['order_id' => $order->id, 'vendor_id' => $vendor->id],
                        allowNegative: true,
                    );
                } catch (\Throwable $exception) {
                    // Keep the items CREDITED so a retry can reverse them; marking
                    // REVERSED here would strand the money in the vendor wallet.
                    Log::warning('Vendor payout reversal failed.', [
                        'order_id' => $order->id,
                        'vendor_id' => $vendorId,
                        'error' => $exception->getMessage(),
                    ]);

                    continue;
                }
            }

            $platformFee += (int) $items->sum('commission_amount');

            OrderItem::query()->whereIn('id', $items->pluck('id'))->update([
                'payout_status' => OrderItem::PAYOUT_REVERSED,
            ]);
        }

        $creditedContributorItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNull('vendor_id')
            ->whereNotNull('contributor_id')
            ->where('payout_status', OrderItem::PAYOUT_CREDITED)
            ->get();

        if ($creditedContributorItems->isNotEmpty()) {
            $platformFee += (int) $creditedContributorItems->sum('commission_amount');

            OrderItem::query()->whereIn('id', $creditedContributorItems->pluck('id'))->update([
                'payout_status' => OrderItem::PAYOUT_REVERSED,
            ]);
        }

        if ($platformFee > 0) {
            try {
                $this->wallets->reversePlatformFee(
                    $platformFee,
                    $order,
                    'Platform fee reversal for '.$order->number,
                    ['order_id' => $order->id],
                );
            } catch (\Throwable $exception) {
                Log::warning('Platform fee reversal failed.', [
                    'order_id' => $order->id,
                    'amount' => $platformFee,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        OrderItem::query()
            ->where('order_id', $order->id)
            ->where('payout_status', OrderItem::PAYOUT_PENDING)
            ->update(['payout_status' => OrderItem::PAYOUT_REVERSED]);

        $this->royalties->reverseForOrder($order, $reason);
        $this->resellers->reverseForOrder($order, $reason);
    }
}
