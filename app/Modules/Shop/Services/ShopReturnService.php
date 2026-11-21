<?php

namespace App\Modules\Shop\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Models\ShopReturnItem;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShopReturnService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * @param  array{items: array<int, array{order_item_id: int, quantity: int}>, reason: string, description?: string|null, evidence?: array<int, string>|null}  $data
     * @return Collection<int, ShopReturnRequest>
     */
    public function request(Order $order, User $user, array $data): Collection
    {
        if ($order->user_id !== $user->id) {
            abort(404);
        }

        if ($order->payment_status !== Order::PAYMENT_PAID
            || in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
            throw ValidationException::withMessages([
                'order' => ['Only paid orders can be returned.'],
            ]);
        }

        $window = max(0, (int) config('atutu.shop.return_window_days', 7));
        $anchor = $order->paid_at ?? $order->placed_at ?? $order->created_at;

        if ($window > 0 && $anchor !== null && $anchor->copy()->addDays($window)->isPast()) {
            throw ValidationException::withMessages([
                'order' => ["Returns are only accepted within {$window} days of payment."],
            ]);
        }

        $order->loadMissing('items');

        $requested = collect($data['items'])
            ->groupBy(fn (array $row): int => (int) $row['order_item_id']);

        $rows = [];

        foreach ($requested as $orderItemId => $entries) {
            $quantity = (int) collect($entries)->sum('quantity');
            $item = $order->items->firstWhere('id', (int) $orderItemId);

            if ($item === null) {
                throw ValidationException::withMessages([
                    'items' => ['One of the selected items does not belong to this order.'],
                ]);
            }

            if ($item->product_type !== Product::TYPE_PHYSICAL) {
                throw ValidationException::withMessages([
                    'items' => ["{$item->name} is a digital item and cannot be returned."],
                ]);
            }

            $already = (int) ShopReturnItem::query()
                ->where('order_item_id', $item->id)
                ->whereHas('request', fn ($query) => $query->whereNotIn(
                    'status',
                    [ShopReturnRequest::STATUS_CANCELLED, ShopReturnRequest::STATUS_REJECTED],
                ))
                ->sum('quantity');

            if ($quantity < 1 || $already + $quantity > (int) $item->quantity) {
                throw ValidationException::withMessages([
                    'items' => ["You can return up to ".max(0, (int) $item->quantity - $already)." of {$item->name}."],
                ]);
            }

            $payable = (int) (($item->meta['payable'] ?? null) ?? $item->line_total);
            $refund = $quantity === (int) $item->quantity
                ? $payable
                : intdiv($payable * $quantity, max(1, (int) $item->quantity));

            $rows[] = [
                'item' => $item,
                'quantity' => $quantity,
                'refund_amount' => max(0, $refund),
            ];
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'items' => ['Select at least one item to return.'],
            ]);
        }

        $groups = collect($rows)->groupBy(
            fn (array $row): string => $row['item']->vendor_id === null
                ? 'platform'
                : (string) $row['item']->vendor_id,
        );

        return DB::transaction(function () use ($groups, $order, $user, $data) {
            $requests = collect();

            foreach ($groups as $key => $groupRows) {
                $vendorId = $key === 'platform' ? null : (int) $key;
                $refundTotal = (int) $groupRows->sum('refund_amount');

                $request = ShopReturnRequest::query()->create([
                    'number' => $this->returnNumber(),
                    'order_id' => $order->id,
                    'vendor_order_id' => null,
                    'user_id' => $user->id,
                    'vendor_id' => $vendorId,
                    'status' => ShopReturnRequest::STATUS_REQUESTED,
                    'reason' => $data['reason'],
                    'description' => $data['description'] ?? null,
                    'evidence' => $data['evidence'] ?? null,
                    'refund_amount' => $refundTotal,
                    'refund_status' => ShopReturnRequest::REFUND_PENDING,
                    'requested_at' => now(),
                ]);

                foreach ($groupRows as $row) {
                    $request->items()->create([
                        'order_item_id' => $row['item']->id,
                        'quantity' => $row['quantity'],
                        'refund_amount' => $row['refund_amount'],
                    ]);
                }

                $request->events()->create([
                    'status' => ShopReturnRequest::STATUS_REQUESTED,
                    'note' => 'Return requested by buyer',
                    'actor_id' => $user->id,
                    'created_at' => now(),
                ]);

                if ($vendorId !== null) {
                    $vendor = Vendor::query()->with('user')->find($vendorId);

                    if ($vendor?->user !== null) {
                        $this->notifications->notify(
                            $vendor->user,
                            'return.requested',
                            'New return request '.$request->number,
                            'A buyer asked to return items from order '.$order->number.'.',
                            ['return_id' => $request->id, 'order_id' => $order->id],
                        );
                    }
                }

                $requests->push($request);
            }

            return $requests;
        });
    }

    public function cancel(ShopReturnRequest $request, User $user, ?string $note = null): ShopReturnRequest
    {
        $this->assertOwner($request, $user);

        if (! $request->canBeCancelledByBuyer()) {
            throw ValidationException::withMessages([
                'return' => ['This return request can no longer be cancelled.'],
            ]);
        }

        $request->forceFill([
            'status' => ShopReturnRequest::STATUS_CANCELLED,
            'closed_at' => now(),
        ])->save();

        $request->events()->create([
            'status' => ShopReturnRequest::STATUS_CANCELLED,
            'note' => $note ?? 'Return cancelled by buyer',
            'actor_id' => $user->id,
            'created_at' => now(),
        ]);

        return $request->refresh();
    }

    public function ship(ShopReturnRequest $request, User $user, string $trackingNumber): ShopReturnRequest
    {
        $this->assertOwner($request, $user);

        if ($request->status !== ShopReturnRequest::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'return' => ['Only approved returns can be shipped back.'],
            ]);
        }

        $request->forceFill([
            'status' => ShopReturnRequest::STATUS_SHIPPED,
            'tracking_number' => $trackingNumber,
            'shipped_at' => now(),
        ])->save();

        $request->events()->create([
            'status' => ShopReturnRequest::STATUS_SHIPPED,
            'note' => 'Buyer shipped the item back: '.$trackingNumber,
            'actor_id' => $user->id,
            'created_at' => now(),
        ]);

        return $request->refresh();
    }

    public function approve(ShopReturnRequest $request, User $actor, ?string $note = null): ShopReturnRequest
    {
        if ($request->status !== ShopReturnRequest::STATUS_REQUESTED) {
            throw ValidationException::withMessages([
                'return' => ['Only requested returns can be approved.'],
            ]);
        }

        $request->forceFill([
            'status' => ShopReturnRequest::STATUS_APPROVED,
            'approved_at' => now(),
            'vendor_note' => $note ?? $request->vendor_note,
        ])->save();

        $request->events()->create([
            'status' => ShopReturnRequest::STATUS_APPROVED,
            'note' => $note ?? 'Return approved',
            'actor_id' => $actor->id,
            'created_at' => now(),
        ]);

        $this->notifyBuyer(
            $request,
            'return.approved',
            'Return '.$request->number.' approved',
            'Ship the item back and add the tracking number in the app.',
        );

        return $request->refresh();
    }

    public function reject(ShopReturnRequest $request, User $actor, ?string $note = null): ShopReturnRequest
    {
        if (! in_array($request->status, [ShopReturnRequest::STATUS_REQUESTED, ShopReturnRequest::STATUS_APPROVED], true)) {
            throw ValidationException::withMessages([
                'return' => ['This return request can no longer be rejected.'],
            ]);
        }

        $request->forceFill([
            'status' => ShopReturnRequest::STATUS_REJECTED,
            'rejected_at' => now(),
            'closed_at' => now(),
            'vendor_note' => $note ?? $request->vendor_note,
        ])->save();

        $request->events()->create([
            'status' => ShopReturnRequest::STATUS_REJECTED,
            'note' => $note ?? 'Return rejected',
            'actor_id' => $actor->id,
            'created_at' => now(),
        ]);

        $this->notifyBuyer(
            $request,
            'return.rejected',
            'Return '.$request->number.' rejected',
            $note ?? 'The seller rejected this return request.',
        );

        return $request->refresh();
    }

    public function receive(ShopReturnRequest $request, User $actor, ?string $note = null): ShopReturnRequest
    {
        if (! in_array($request->status, [ShopReturnRequest::STATUS_APPROVED, ShopReturnRequest::STATUS_SHIPPED], true)) {
            throw ValidationException::withMessages([
                'return' => ['Only approved or shipped returns can be received.'],
            ]);
        }

        $request->forceFill([
            'status' => ShopReturnRequest::STATUS_RECEIVED,
            'received_at' => now(),
        ])->save();

        $request->events()->create([
            'status' => ShopReturnRequest::STATUS_RECEIVED,
            'note' => $note ?? 'Returned item received',
            'actor_id' => $actor->id,
            'created_at' => now(),
        ]);

        $this->notifyBuyer(
            $request,
            'return.received',
            'Return '.$request->number.' received',
            'Your refund is being processed.',
        );

        return $request->refresh();
    }

    public function refund(
        ShopReturnRequest $request,
        User $actor,
        ?int $amount = null,
        ?string $note = null,
    ): ShopReturnRequest {
        return DB::transaction(function () use ($request, $actor, $amount, $note): ShopReturnRequest {
        // Lock and re-check inside the transaction so concurrent refund calls
        // cannot credit the wallet or reverse vendor shares twice.
        $request = ShopReturnRequest::query()->lockForUpdate()->findOrFail($request->getKey());

        if (! in_array($request->status, [ShopReturnRequest::STATUS_APPROVED, ShopReturnRequest::STATUS_RECEIVED], true)) {
            throw ValidationException::withMessages([
                'return' => ['Only approved or received returns can be refunded.'],
            ]);
        }

        if ($request->refund_status === ShopReturnRequest::REFUND_REFUNDED) {
            throw ValidationException::withMessages([
                'return' => ['This return was already refunded.'],
            ]);
        }

        $refundAmount = $amount === null ? (int) $request->refund_amount : (int) $amount;

        if ($refundAmount < 1 || $refundAmount > (int) $request->refund_amount) {
            throw ValidationException::withMessages([
                'amount' => ['Refund amount must be between 1 and '.$request->refund_amount.'.'],
            ]);
        }

        $request->loadMissing(['items.orderItem.product', 'order']);
        $order = $request->order;

        if ($order === null) {
            throw ValidationException::withMessages([
                'return' => ['This return is not linked to an order.'],
            ]);
        }

        $payment = $this->latestPayment($order);
        $walletRefund = $payment === null || $payment->gateway === 'wallet';

        if (! $walletRefund && ! $payment->isSucceeded()) {
            throw ValidationException::withMessages([
                'refund' => ['The original payment was already refunded. Process any remaining amount manually.'],
            ]);
        }

        if (! $walletRefund) {
            try {
                $this->payments->refund($payment, $refundAmount, 'Return '.$request->number);
            } catch (ValidationException $exception) {
                $request->forceFill([
                    'refund_status' => ShopReturnRequest::REFUND_FAILED,
                    'admin_note' => $note ?? $request->admin_note,
                ])->save();

                $request->events()->create([
                    'status' => ShopReturnRequest::STATUS_RECEIVED,
                    'note' => 'Automatic refund failed at the payment provider',
                    'actor_id' => $actor->id,
                    'created_at' => now(),
                ]);

                throw $exception;
            }
        }

        $buyer = $request->user;

        if ($buyer === null) {
            throw ValidationException::withMessages([
                'return' => ['The buyer account for this return no longer exists.'],
            ]);
        }

        DB::transaction(function () use ($request, $actor, $refundAmount, $note, $walletRefund, $buyer) {
            if ($walletRefund) {
                $this->wallets->credit(
                    $buyer,
                    $refundAmount,
                    WalletTransaction::REASON_REFUND,
                    $request,
                    'Refund for return '.$request->number,
                    ['return_id' => $request->id, 'order_id' => $request->order_id],
                );
            }

            foreach ($request->items as $returnItem) {
                $orderItem = $returnItem->orderItem;

                if ($orderItem === null) {
                    continue;
                }

                $product = $orderItem->product;

                if ($product !== null && $orderItem->product_type === Product::TYPE_PHYSICAL) {
                    $variant = $orderItem->product_variant_id === null
                        ? null
                        : ProductVariant::query()->find($orderItem->product_variant_id);

                    try {
                        $this->inventory->restock(
                            $product,
                            $variant,
                            (int) $returnItem->quantity,
                            $request,
                            $actor,
                            'Return '.$request->number.' restocked',
                        );
                    } catch (\Throwable $exception) {
                        Log::warning('Return restock failed.', [
                            'return_id' => $request->id,
                            'order_item_id' => $orderItem->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }

                $this->reverseVendorShare($orderItem, (int) $returnItem->quantity, $request);
            }

            $request->forceFill([
                'status' => ShopReturnRequest::STATUS_REFUNDED,
                'refund_status' => ShopReturnRequest::REFUND_REFUNDED,
                'refund_amount' => $refundAmount,
                'admin_note' => $note ?? $request->admin_note,
                'refunded_at' => now(),
                'closed_at' => now(),
            ])->save();

            $request->events()->create([
                'status' => ShopReturnRequest::STATUS_REFUNDED,
                'note' => 'Refunded '.$refundAmount.' '.($request->order?->currency ?? config('atutu.shop.currency', 'MMK')),
                'actor_id' => $actor->id,
                'created_at' => now(),
            ]);
        });

        $this->notifyBuyer(
            $request,
            'return.refunded',
            'Return '.$request->number.' refunded',
            'We refunded '.Money::format($refundAmount, $order->currency).' for your return.',
        );

        return $request->refresh();
        });
    }

    private function reverseVendorShare(OrderItem $item, int $quantity, ShopReturnRequest $request): void
    {
        if ($item->vendor_id === null) {
            return;
        }

        $vendor = Vendor::query()->with('user')->find($item->vendor_id);

        if ($vendor?->user === null) {
            return;
        }

        $ordered = max(1, (int) $item->quantity);
        $vendorShare = $quantity >= $ordered
            ? (int) $item->vendor_amount
            : intdiv((int) $item->vendor_amount * $quantity, $ordered);
        $platformShare = $quantity >= $ordered
            ? (int) $item->commission_amount
            : intdiv((int) $item->commission_amount * $quantity, $ordered);

        if ($vendorShare > 0 && $item->payout_status !== OrderItem::PAYOUT_REVERSED) {
            try {
                $this->wallets->debit(
                    $vendor->user,
                    $vendorShare,
                    WalletTransaction::REASON_VENDOR_REVERSAL,
                    $request,
                    'Return '.$request->number.' for '.$item->name,
                    ['return_id' => $request->id, 'order_id' => $request->order_id, 'vendor_id' => $vendor->id],
                    allowNegative: true,
                );
            } catch (\Throwable $exception) {
                Log::warning('Vendor return reversal failed.', [
                    'return_id' => $request->id,
                    'vendor_id' => $vendor->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($platformShare > 0) {
            try {
                $this->wallets->reversePlatformFee(
                    $platformShare,
                    $request,
                    'Platform fee reversal for return '.$request->number,
                    ['return_id' => $request->id, 'order_id' => $request->order_id],
                );
            } catch (\Throwable $exception) {
                Log::warning('Platform return fee reversal failed.', [
                    'return_id' => $request->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($quantity >= $ordered) {
            $item->forceFill(['payout_status' => OrderItem::PAYOUT_REVERSED])->save();
        }
    }

    private function notifyBuyer(ShopReturnRequest $request, string $type, string $title, string $body): void
    {
        if ($request->user === null) {
            return;
        }

        $this->notifications->notify(
            $request->user,
            $type,
            $title,
            $body,
            ['return_id' => $request->id, 'order_id' => $request->order_id],
        );
    }

    private function latestPayment(Order $order): ?Payment
    {
        return Payment::query()
            ->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->id)
            ->latest('id')
            ->first();
    }

    private function returnNumber(): string
    {
        do {
            $number = 'RT-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (ShopReturnRequest::query()->where('number', $number)->exists());

        return $number;
    }

    private function assertOwner(ShopReturnRequest $request, User $user): void
    {
        if ($request->user_id !== $user->id) {
            abort(404);
        }
    }
}
