<?php

namespace App\Modules\Shop\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\OrderItemRoyaltySplit;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RoyaltyService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Replace the credit list of an eBook. Share percentages are stored as
     * basis points so payouts never depend on float math.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function syncSplits(Product $product, array $rows): void
    {
        if (! $product->isEbook()) {
            throw ValidationException::withMessages([
                'credits' => ['Royalty splits are only available for eBook products.'],
            ]);
        }

        if ($product->vendor_id === null && $product->contributor_id === null) {
            throw ValidationException::withMessages([
                'credits' => ['Link the eBook to a seller or submit it as a contributor book before adding royalty credits.'],
            ]);
        }

        $prepared = [];
        $totalBps = 0;

        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $role = (string) ($row['role'] ?? ProductRoyaltySplit::ROLE_AUTHOR);

            if (! in_array($role, ProductRoyaltySplit::ROLES, true)) {
                throw ValidationException::withMessages([
                    "credits.$index.role" => ['Choose a valid contributor role.'],
                ]);
            }

            $bps = $this->bpsFromRow($row, $index);
            $name = trim((string) ($row['name'] ?? $row['display_name'] ?? ''));
            $phone = trim((string) ($row['user_phone'] ?? $row['phone'] ?? ''));

            $user = null;

            if ($phone !== '') {
                $user = User::query()->byPhone($phone)->first();

                if ($user === null) {
                    throw ValidationException::withMessages([
                        "credits.$index.user_phone" => ['No Atutu account uses this phone number.'],
                    ]);
                }
            }

            if (!empty($row['user_id'])) {
                $user = User::query()->find((int) $row['user_id']);

                if ($user === null) {
                    throw ValidationException::withMessages([
                        "credits.$index.user_id" => ['This Atutu account no longer exists.'],
                    ]);
                }
            }

            $publisherId = isset($row['publisher_id']) && $row['publisher_id'] !== ''
                ? (int) $row['publisher_id']
                : null;

            $publisher = $publisherId === null
                ? null
                : Publisher::query()->find($publisherId);

            if ($publisherId !== null && $publisher === null) {
                throw ValidationException::withMessages([
                    "credits.$index.publisher_id" => ['Choose a publisher from the directory.'],
                ]);
            }

            if ($bps > 0 && $user === null && ($publisher === null || $publisher->user_id === null)) {
                throw ValidationException::withMessages([
                    "credits.$index.user_phone" => [
                        'Link an Atutu account (or a publisher with an owner) so the royalty can be paid.',
                    ],
                ]);
            }

            if ($bps === 0 && $name === '' && $user === null && $publisher === null) {
                throw ValidationException::withMessages([
                    "credits.$index.name" => ['Add a name for this display-only credit.'],
                ]);
            }

            $totalBps += $bps;

            $prepared[] = [
                'product_id' => $product->id,
                'role' => $role,
                'user_id' => $user?->id,
                'publisher_id' => $publisher?->id,
                'display_name' => $name === '' ? null : $name,
                'share_bps' => $bps,
                'position' => $index,
            ];
        }

        if ($totalBps > 10000) {
            throw ValidationException::withMessages([
                'credits' => ['Royalty shares cannot exceed 100% in total.'],
            ]);
        }

        DB::transaction(function () use ($product, $prepared): void {
            ProductRoyaltySplit::query()->where('product_id', $product->id)->delete();

            foreach ($prepared as $row) {
                ProductRoyaltySplit::query()->create($row);
            }
        });
    }

    /**
     * Freeze the credit split onto a paid order line. A seller keeps the
     * remainder after the platform commission and contributor shares; a
     * contributor book has no seller, so everything paid to credits leaves the
     * platform commission and the unpaid remainder on the platform side.
     */
    public function snapshotForItem(OrderItem $item, Product $product): void
    {
        if (! $product->isEbook()) {
            return;
        }

        $contributorBook = $item->vendor_id === null && $item->contributor_id !== null;

        if ($item->vendor_id === null && ! $contributorBook) {
            return;
        }

        $base = (int) $item->vendor_amount;

        if ($base <= 0) {
            if ($contributorBook) {
                $item->forceFill(['vendor_amount' => 0, 'royalty_total' => 0])->save();
            }

            return;
        }

        $splits = $product->royaltySplits()
            ->with(['user:id,name', 'publisher.owner:id,name'])
            ->get();

        $total = 0;

        foreach ($splits as $split) {
            if ($split->share_bps <= 0) {
                continue;
            }

            $userId = $split->recipientUserId();

            if ($userId === null) {
                continue;
            }

            $amount = intdiv($base * $split->share_bps, 10000);

            if ($amount <= 0) {
                continue;
            }

            $item->royaltySplits()->create([
                'order_id' => $item->order_id,
                'user_id' => $userId,
                'publisher_id' => $split->publisher_id,
                'role' => $split->role,
                'label' => $split->displayName(),
                'share_bps' => $split->share_bps,
                'amount' => $amount,
                'status' => OrderItemRoyaltySplit::STATUS_PENDING,
            ]);

            $total += $amount;
        }

        $item->forceFill([
            'royalty_total' => $total,
            'vendor_amount' => $contributorBook ? 0 : max(0, $base - $total),
        ])->save();
    }

    public function creditForOrder(Order $order): void
    {
        if ($order->payment_status !== Order::PAYMENT_PAID
            || in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
            return;
        }

        $rows = OrderItemRoyaltySplit::query()
            ->where('order_id', $order->id)
            ->where('status', OrderItemRoyaltySplit::STATUS_PENDING)
            ->with('item')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $this->creditRow($row, $order);
        }
    }

    /**
     * Cancel credits that were never paid out (for example when the seller
     * disappeared between checkout and payment).
     *
     * @param  array<int, int>  $orderItemIds
     */
    public function reversePendingForItems(array $orderItemIds): void
    {
        if ($orderItemIds === []) {
            return;
        }

        OrderItemRoyaltySplit::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->where('status', OrderItemRoyaltySplit::STATUS_PENDING)
            ->update([
                'status' => OrderItemRoyaltySplit::STATUS_REVERSED,
                'updated_at' => now(),
            ]);
    }

    public function reverseForOrder(Order $order, string $reason): void
    {
        $rows = OrderItemRoyaltySplit::query()
            ->where('order_id', $order->id)
            ->where('status', OrderItemRoyaltySplit::STATUS_CREDITED)
            ->with('item')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $this->reverseRow($row, $order, $reason);
        }

        OrderItemRoyaltySplit::query()
            ->where('order_id', $order->id)
            ->where('status', OrderItemRoyaltySplit::STATUS_PENDING)
            ->update(['status' => OrderItemRoyaltySplit::STATUS_REVERSED, 'updated_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Product $product): array
    {
        $product->loadMissing([
            'publisher:id,name,slug,logo_url,status,user_id',
            'royaltySplits.user:id,name,phone',
            'royaltySplits.publisher:id,name,user_id',
        ]);

        $totalBps = (int) $product->royaltySplits->sum('share_bps');

        return [
            'product_id' => $product->id,
            'product_type' => $product->product_type,
            'is_contributor_book' => $product->isContributorBook(),
            'platform_fee_percent' => Vendor::platformFeePercent(),
            'publisher' => $product->publisher === null ? null : [
                'id' => $product->publisher->id,
                'name' => $product->publisher->name,
                'slug' => $product->publisher->slug,
                'logo_url' => $product->publisher->logo_url,
                'status' => $product->publisher->status,
                'owner_user_id' => $product->publisher->user_id,
            ],
            'credits' => $product->royaltySplits
                ->map(fn (ProductRoyaltySplit $split): array => [
                    'id' => $split->id,
                    'role' => $split->role,
                    'role_label' => $split->roleLabel(),
                    'name' => $split->displayName(),
                    'share_percent' => $split->sharePercent(),
                    'user' => $split->user === null ? null : [
                        'id' => $split->user->id,
                        'name' => $split->user->name,
                        'phone' => $split->user->phone,
                    ],
                    'publisher' => $split->publisher === null ? null : [
                        'id' => $split->publisher->id,
                        'name' => $split->publisher->name,
                        'owner_user_id' => $split->publisher->user_id,
                    ],
                ])
                ->values()
                ->all(),
            'total_share_percent' => round($totalBps / 100, 2),
            'seller_share_percent' => round(max(0, 10000 - $totalBps) / 100, 2),
        ];
    }

    private function bpsFromRow(array $row, int $index): int
    {
        if (array_key_exists('share_bps', $row) && ! array_key_exists('share_percent', $row)) {
            $bps = (int) $row['share_bps'];
        } else {
            $percent = $row['share_percent'] ?? 0;

            if (! is_numeric($percent)) {
                throw ValidationException::withMessages([
                    "credits.$index.share_percent" => ['Enter a share between 0 and 100.'],
                ]);
            }

            $bps = (int) round(((float) $percent) * 100);
        }

        if ($bps < 0 || $bps > 10000) {
            throw ValidationException::withMessages([
                "credits.$index.share_percent" => ['Enter a share between 0 and 100.'],
            ]);
        }

        return $bps;
    }

    private function creditRow(OrderItemRoyaltySplit $row, Order $order): void
    {
        if ($row->amount <= 0) {
            $row->forceFill(['status' => OrderItemRoyaltySplit::STATUS_CREDITED])->save();

            return;
        }

        $user = $row->user_id === null ? null : User::query()->find($row->user_id);

        if ($user === null) {
            Log::warning('Royalty recipient missing; credit skipped.', [
                'order_id' => $order->id,
                'split_id' => $row->id,
            ]);

            $row->forceFill(['status' => OrderItemRoyaltySplit::STATUS_REVERSED])->save();

            return;
        }

        try {
            $transaction = $this->wallets->credit(
                $user,
                (int) $row->amount,
                WalletTransaction::REASON_ROYALTY_EARNING,
                $order,
                'Royalty for '.($row->item?->name ?? 'an eBook'),
                [
                    'order_id' => $order->id,
                    'order_item_id' => $row->order_item_id,
                    'role' => $row->role,
                ],
            );

            $row->forceFill([
                'status' => OrderItemRoyaltySplit::STATUS_CREDITED,
                'wallet_transaction_id' => $transaction->id,
            ])->save();

            $this->notifications->notify(
                $user,
                'royalty.earned',
                'Royalty earned',
                'We added '.Money::format((int) $row->amount, $order->currency).' to your wallet for '
                    .($row->item?->name ?? 'an eBook').'.',
                ['order_id' => $order->id, 'amount' => (int) $row->amount],
            );
        } catch (\Throwable $exception) {
            Log::warning('Royalty credit failed.', [
                'order_id' => $order->id,
                'split_id' => $row->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function reverseRow(OrderItemRoyaltySplit $row, Order $order, string $reason): void
    {
        $user = $row->user_id === null ? null : User::query()->find($row->user_id);

        if ($user !== null && $row->amount > 0) {
            try {
                $this->wallets->debit(
                    $user,
                    (int) $row->amount,
                    WalletTransaction::REASON_ROYALTY_REVERSAL,
                    $order,
                    $reason.' for '.($row->item?->name ?? 'an eBook'),
                    [
                        'order_id' => $order->id,
                        'order_item_id' => $row->order_item_id,
                        'role' => $row->role,
                    ],
                    allowNegative: true,
                );
            } catch (\Throwable $exception) {
                // Keep the row credited so a retry can reverse it; marking it
                // reversed here would strand the money in the contributor wallet.
                Log::warning('Royalty reversal failed.', [
                    'order_id' => $order->id,
                    'split_id' => $row->id,
                    'error' => $exception->getMessage(),
                ]);

                return;
            }
        }

        $row->forceFill(['status' => OrderItemRoyaltySplit::STATUS_REVERSED])->save();
    }
}
