<?php

namespace App\Modules\Trade\Services;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeEscrowEntry;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrderMilestone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Trade Assurance escrow is a state machine over the shared wallet ledger.
 * Every movement goes through WalletService; this service only records the
 * trade-specific hold, entries and order transitions.
 */
class EscrowService
{
    public function __construct(
        private readonly WalletService $wallet,
        private readonly TradeAuditService $audit,
        private readonly TradeAccessService $access,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly FxService $fx,
    ) {}

    public function holdFor(TradeOrder $order): TradeEscrowHold
    {
        return TradeEscrowHold::query()->firstOrCreate(
            ['order_id' => $order->id],
            [
                'currency' => $order->currency,
                'currency_exponent' => (int) $order->currency_exponent,
                'amount' => (int) $order->total,
                'released_amount' => 0,
                'refunded_amount' => 0,
                'settlement_currency' => $order->settlement_currency,
                'settlement_amount' => (int) $order->settlement_amount,
                'commission_bps' => (int) $order->commission_bps,
                'commission_amount' => (int) $order->commission_amount,
                'status' => TradeEscrowHold::STATUS_PENDING,
            ],
        );
    }

    /**
     * Fund the hold from the buyer's wallet.
     *
     * @return array{order: TradeOrder, hold: TradeEscrowHold, transaction: WalletTransaction}
     */
    public function fund(User $actor, TradeOrder $order, ?int $amount = null): array
    {
        $this->assertBuyerSide($actor, $order);

        if ($order->requires_approval && $order->approved_at === null) {
            throw ValidationException::withMessages([
                'order' => ['This order needs internal approval before it can be funded.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $order, $amount): array {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->first();

            if ($hold === null) {
                $hold = $this->holdFor($order);
                $hold = TradeEscrowHold::query()->whereKey($hold->id)->lockForUpdate()->firstOrFail();
            }

            if (! $order->isFundable() || $hold->status !== TradeEscrowHold::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'order' => ['This order cannot be funded in its current state.'],
                ]);
            }

            $amount = $amount === null ? $hold->remaining() : (int) $amount;

            if ($amount <= 0 || $amount !== $hold->remaining()) {
                throw ValidationException::withMessages([
                    'amount' => ['Fund the full escrow amount for this order.'],
                ]);
            }

            $transaction = $this->wallet->debit(
                $actor,
                $amount,
                WalletTransaction::REASON_TRADE_ESCROW_FUND,
                $hold,
                'Trade escrow funding '.$order->number,
                ['order_id' => $order->id, 'hold_id' => $hold->id],
                false,
                $this->clearing(),
            );

            $hold->forceFill([
                'status' => TradeEscrowHold::STATUS_FUNDED,
                'funded_at' => now(),
            ])->save();

            $hold->entries()->create([
                'type' => TradeEscrowEntry::TYPE_FUND,
                'amount' => $amount,
                'settlement_amount' => $amount,
                'wallet_transaction_id' => $transaction->id,
                'actor_user_id' => $actor->id,
                'note' => 'Escrow funded from wallet',
            ]);

            $from = $order->status;
            $order->forceFill([
                'status' => TradeOrder::STATUS_FUNDED,
                'payment_status' => TradeOrder::PAYMENT_FUNDED,
                'escrow_status' => TradeOrder::ESCROW_FUNDED,
                'funded_at' => now(),
            ])->save();

            $this->audit->record($order, 'order.funded', $actor, $this->buyerOrgId($order), $from, $order->status, null, [
                'hold_id' => $hold->id,
                'amount' => $amount,
                'wallet_transaction_id' => $transaction->id,
            ]);

            $this->notifications->notifyMany(
                $this->sellerUserIds($order),
                'trade.order_funded',
                'Escrow funded',
                'The buyer funded escrow for order '.$order->number.'.',
                ['trade_order_id' => $order->id],
            );

            return ['order' => $order->refresh(), 'hold' => $hold->refresh(), 'transaction' => $transaction];
        });
    }

    /**
     * Release escrow to the seller, taking commission proportionally. The
     * final release absorbs rounding so commissions add up exactly.
     *
     * @return array{order: TradeOrder, hold: TradeEscrowHold, entry: TradeEscrowEntry, net: int, commission: int}
     */
    public function release(
        User $actor,
        TradeOrder $order,
        ?int $amount = null,
        ?TradeOrderMilestone $milestone = null,
        bool $allowFrozen = false,
    ): array {
        $this->assertReleaseAuthority($actor, $order, $allowFrozen);

        return DB::transaction(function () use ($actor, $order, $amount, $milestone, $allowFrozen): array {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertHoldReleasable($hold, $allowFrozen);

            $remaining = $hold->remaining();
            $releaseAmount = $amount === null ? $remaining : (int) $amount;

            if ($releaseAmount <= 0 || $releaseAmount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => ['The release amount must be between 1 and the escrow balance.'],
                ]);
            }

            $commissionTarget = (int) $hold->commission_amount;
            $commissioned = (int) $hold->entries()->where('type', TradeEscrowEntry::TYPE_COMMISSION)->sum('amount');

            if ($releaseAmount === $remaining) {
                $commission = max(0, $commissionTarget - $commissioned);
            } else {
                $commission = intdiv($releaseAmount * (int) $hold->commission_bps, 10000);
                $commission = min($commission, max(0, $commissionTarget - $commissioned));
            }

            $net = $releaseAmount - $commission;

            if ($net <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['The release amount is fully consumed by commission.'],
                ]);
            }

            $seller = $this->sellerUser($order);

            $transaction = $this->wallet->credit(
                $seller,
                $net,
                WalletTransaction::REASON_TRADE_ESCROW_RELEASE,
                $hold,
                'Trade escrow release '.$order->number,
                ['order_id' => $order->id, 'hold_id' => $hold->id, 'gross' => $releaseAmount],
                $this->clearing(),
            );

            $entry = $hold->entries()->create([
                'type' => TradeEscrowEntry::TYPE_RELEASE,
                'amount' => $releaseAmount,
                'settlement_amount' => $releaseAmount,
                'milestone_id' => $milestone?->id,
                'wallet_transaction_id' => $transaction->id,
                'actor_user_id' => $actor->id,
                'note' => 'Escrow released to seller',
            ]);

            if ($commission > 0) {
                $this->wallet->recordTradeCommission($commission, $hold, 'Trade commission '.$order->number, [
                    'order_id' => $order->id,
                    'hold_id' => $hold->id,
                ]);

                $hold->entries()->create([
                    'type' => TradeEscrowEntry::TYPE_COMMISSION,
                    'amount' => $commission,
                    'settlement_amount' => $commission,
                    'actor_user_id' => $actor->id,
                    'note' => 'Platform commission withheld',
                ]);
            }

            $fullySettled = $releaseAmount === $remaining;

            $hold->forceFill([
                'released_amount' => (int) $hold->released_amount + $releaseAmount,
                'status' => $fullySettled
                    ? TradeEscrowHold::STATUS_RELEASED
                    : TradeEscrowHold::STATUS_PARTIALLY_RELEASED,
                'closed_at' => $fullySettled ? now() : null,
                'frozen_at' => $fullySettled ? null : $hold->frozen_at,
                'freeze_reason' => $fullySettled ? null : $hold->freeze_reason,
            ])->save();

            $from = $order->status;
            $fullyReleased = $hold->status === TradeEscrowHold::STATUS_RELEASED;

            $order->forceFill([
                'escrow_status' => $fullyReleased
                    ? TradeOrder::ESCROW_RELEASED
                    : TradeOrder::ESCROW_PARTIALLY_RELEASED,
                'status' => $fullyReleased ? TradeOrder::STATUS_COMPLETED : $order->status,
                'payment_status' => $fullyReleased ? TradeOrder::PAYMENT_RELEASED : $order->payment_status,
                'completed_at' => $fullyReleased ? now() : $order->completed_at,
            ])->save();

            if ($milestone !== null) {
                $milestone->forceFill([
                    'status' => TradeOrderMilestone::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'completed_by' => $actor->id,
                ])->save();
            }

            $this->audit->record($order, 'escrow.released', $actor, $this->buyerOrgId($order), $from, $order->status, null, [
                'hold_id' => $hold->id,
                'gross' => $releaseAmount,
                'net' => $net,
                'commission' => $commission,
            ]);

            if ($fullyReleased) {
                $this->awardCompletionPoints($order);
            }

            $this->notifications->notifyMany(
                $this->participantUserIds($order),
                'trade.escrow_released',
                'Escrow released',
                'Escrow for order '.$order->number.' was released.',
                ['trade_order_id' => $order->id, 'amount' => $releaseAmount],
            );

            return [
                'order' => $order->refresh(),
                'hold' => $hold->refresh(),
                'entry' => $entry,
                'net' => $net,
                'commission' => $commission,
            ];
        });
    }

    /**
     * Refund the remaining escrow to the buyer. Frozen holds can only be
     * refunded by an admin after a dispute resolution.
     */
    public function refund(
        User $actor,
        TradeOrder $order,
        ?int $amount = null,
        bool $allowFrozen = false,
        ?string $reason = null,
    ): TradeOrder {
        $this->assertRefundAuthority($actor, $order, $allowFrozen);

        return DB::transaction(function () use ($actor, $order, $amount, $allowFrozen, $reason): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();

            $this->assertHoldReleasable($hold, $allowFrozen);

            $remaining = $hold->remaining();
            $refundAmount = $amount === null ? $remaining : (int) $amount;

            if ($refundAmount <= 0 || $refundAmount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => ['The refund amount must be between 1 and the escrow balance.'],
                ]);
            }

            $transaction = $this->wallet->credit(
                $order->buyer,
                $refundAmount,
                WalletTransaction::REASON_TRADE_ESCROW_REFUND,
                $hold,
                'Trade escrow refund '.$order->number,
                ['order_id' => $order->id, 'hold_id' => $hold->id],
                $this->clearing(),
            );

            $hold->entries()->create([
                'type' => TradeEscrowEntry::TYPE_REFUND,
                'amount' => $refundAmount,
                'settlement_amount' => $refundAmount,
                'wallet_transaction_id' => $transaction->id,
                'actor_user_id' => $actor->id,
                'note' => $reason ?? 'Escrow refunded to buyer',
            ]);

            $fullySettled = $refundAmount === $remaining;

            $hold->forceFill([
                'refunded_amount' => (int) $hold->refunded_amount + $refundAmount,
                'status' => $fullySettled
                    ? TradeEscrowHold::STATUS_REFUNDED
                    : $hold->status,
                'closed_at' => $fullySettled ? now() : null,
                'frozen_at' => $fullySettled ? null : $hold->frozen_at,
                'freeze_reason' => $fullySettled ? null : $hold->freeze_reason,
            ])->save();

            $from = $order->status;
            $fullyRefunded = $hold->status === TradeEscrowHold::STATUS_REFUNDED;

            $order->forceFill([
                'escrow_status' => $fullyRefunded ? TradeOrder::ESCROW_REFUNDED : $order->escrow_status,
                'payment_status' => $fullyRefunded ? TradeOrder::PAYMENT_REFUNDED : $order->payment_status,
                'status' => $fullyRefunded ? TradeOrder::STATUS_REFUNDED : $order->status,
            ])->save();

            $this->audit->record($order, 'escrow.refunded', $actor, $this->buyerOrgId($order), $from, $order->status, $reason, [
                'hold_id' => $hold->id,
                'amount' => $refundAmount,
            ]);

            $this->notifications->notifyMany(
                $this->participantUserIds($order),
                'trade.escrow_refunded',
                'Escrow refunded',
                'Escrow for order '.$order->number.' was refunded to the buyer.',
                ['trade_order_id' => $order->id, 'amount' => $refundAmount],
            );

            return $order->refresh();
        });
    }

    public function freeze(TradeOrder $order, ?string $reason, ?User $actor = null): TradeEscrowHold
    {
        return DB::transaction(function () use ($order, $reason, $actor): TradeEscrowHold {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();

            if (! $hold->isOpen() || $hold->status === TradeEscrowHold::STATUS_FROZEN) {
                throw ValidationException::withMessages([
                    'escrow' => ['This escrow hold cannot be frozen.'],
                ]);
            }

            $hold->forceFill([
                'status' => TradeEscrowHold::STATUS_FROZEN,
                'frozen_at' => now(),
                'freeze_reason' => $reason,
            ])->save();

            $order->forceFill([
                'status' => TradeOrder::STATUS_DISPUTED,
                'escrow_status' => TradeOrder::ESCROW_FROZEN,
            ])->save();

            $this->audit->record($order, 'escrow.frozen', $actor, $this->buyerOrgId($order), null, $order->status, $reason, [
                'hold_id' => $hold->id,
            ]);

            $this->notifications->notifyMany(
                $this->participantUserIds($order),
                'trade.escrow_frozen',
                'Escrow frozen',
                'Escrow for order '.$order->number.' was frozen.',
                ['trade_order_id' => $order->id],
            );

            return $hold->refresh();
        });
    }

    /**
     * Close a pending hold after a cancellation before funding.
     */
    public function closePending(TradeOrder $order): void
    {
        TradeEscrowHold::query()
            ->where('order_id', $order->id)
            ->where('status', TradeEscrowHold::STATUS_PENDING)
            ->update([
                'status' => TradeEscrowHold::STATUS_REFUNDED,
                'closed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function assertHoldReleasable(TradeEscrowHold $hold, bool $allowFrozen): void
    {
        $allowed = $allowFrozen
            ? [TradeEscrowHold::STATUS_FUNDED, TradeEscrowHold::STATUS_PARTIALLY_RELEASED, TradeEscrowHold::STATUS_FROZEN]
            : [TradeEscrowHold::STATUS_FUNDED, TradeEscrowHold::STATUS_PARTIALLY_RELEASED];

        if (! in_array($hold->status, $allowed, true)) {
            throw ValidationException::withMessages([
                'escrow' => ['This escrow hold cannot be settled in its current state.'],
            ]);
        }
    }

    private function assertBuyerSide(User $actor, TradeOrder $order): void
    {
        $isBuyer = (int) $order->buyer_user_id === (int) $actor->id
            || ($order->buyer_org_id !== null && $this->access->canBuy($actor, $order->buyerOrg));

        abort_if(! $isBuyer && ! $this->access->isAdmin($actor), 403, 'Only the buyer can fund this escrow.');
    }

    private function assertReleaseAuthority(User $actor, TradeOrder $order, bool $allowFrozen): void
    {
        abort_if(! $this->access->isAdmin($actor) && ! $this->isBuyerMember($actor, $order), 403, 'Only the buyer or an admin can release escrow.');
        abort_if($allowFrozen && ! $this->access->isAdmin($actor), 403, 'Only an admin can settle a frozen escrow.');
    }

    private function assertRefundAuthority(User $actor, TradeOrder $order, bool $allowFrozen): void
    {
        abort_if(! $this->access->isAdmin($actor) && ! $this->isBuyerMember($actor, $order), 403, 'Only the buyer or an admin can refund escrow.');
        abort_if($allowFrozen && ! $this->access->isAdmin($actor), 403, 'Only an admin can settle a frozen escrow.');
    }

    private function isBuyerMember(User $actor, TradeOrder $order): bool
    {
        return (int) $order->buyer_user_id === (int) $actor->id
            || ($order->buyer_org_id !== null && $this->access->canBuy($actor, $order->buyerOrg));
    }

    private function clearing(): Wallet
    {
        return $this->wallet->system(WalletService::ACCOUNT_TRADE_CLEARING);
    }

    private function sellerUser(TradeOrder $order): User
    {
        if ($order->seller_user_id !== null) {
            $seller = User::query()->find($order->seller_user_id);

            if ($seller !== null) {
                return $seller;
            }
        }

        $seller = $order->seller_org_id === null
            ? null
            : User::query()
                ->whereIn('id', $this->access->activeUserIds((int) $order->seller_org_id))
                ->orderBy('id')
                ->first();

        if ($seller === null) {
            throw ValidationException::withMessages([
                'seller' => ['The seller account is not available to receive this payment.'],
            ]);
        }

        return $seller;
    }

    private function buyerOrgId(TradeOrder $order): ?int
    {
        return $order->buyer_org_id === null ? null : (int) $order->buyer_org_id;
    }

    /**
     * Reward the buyer once the order's escrow is fully settled. The ledger
     * records spend in the shop currency, so non-ATT orders are converted.
     */
    public function awardCompletionPoints(TradeOrder $order): void
    {
        if ($order->buyer_user_id === null) {
            return;
        }

        $buyer = User::query()->find((int) $order->buyer_user_id);

        if ($buyer === null) {
            return;
        }

        $spend = (int) $order->total;
        $currency = strtoupper((string) $order->currency);
        $shopCurrency = strtoupper((string) config('atutu.shop.currency', 'MMK'));

        if ($currency !== $shopCurrency) {
            $converted = $this->fx->convert($spend, $currency, $shopCurrency, $order->created_at);

            if ($converted === null) {
                return;
            }

            $spend = (int) $converted['amount'];
        }

        $this->loyalty->awardSpend(
            $buyer,
            $spend,
            LoyaltyTransaction::SOURCE_TRADE_ORDER,
            (int) $order->id,
            'Trade order '.$order->number,
        );
    }

    /**
     * @return Collection<int, int>
     */
    private function participantUserIds(TradeOrder $order): Collection
    {
        $ids = $this->sellerUserIds($order);

        $ids = $ids->merge([(int) $order->buyer_user_id]);

        if ($order->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->buyer_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function sellerUserIds(TradeOrder $order): Collection
    {
        $ids = collect($order->seller_user_id === null ? [] : [(int) $order->seller_user_id]);

        if ($order->seller_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->seller_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }
}
