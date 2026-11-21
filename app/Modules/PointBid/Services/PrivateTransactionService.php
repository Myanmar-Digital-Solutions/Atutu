<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidHiddenPriceEntry;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrivateTransactionService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PredictionService $predictions,
        private readonly PointBidAuditService $audit,
        private readonly AuctionService $auctions,
        private readonly WalletService $wallets,
        private readonly GamificationService $gamification,
    ) {}

    public function confirm(User $actor, PointBidPrivateTransaction $transaction): PointBidPrivateTransaction
    {
        $becameConfirmed = DB::transaction(function () use ($actor, $transaction): bool {
            $locked = PointBidPrivateTransaction::query()->lockForUpdate()->find($transaction->id);

            if ($locked === null) {
                abort(404);
            }

            if (! $locked->isParticipant($actor)) {
                abort(403);
            }

            if (! $locked->isAwaitingConfirmation()) {
                throw ValidationException::withMessages([
                    'transaction' => ['This private transaction is no longer awaiting confirmation.'],
                ]);
            }

            if ($locked->deadlinePassed()) {
                throw ValidationException::withMessages([
                    'transaction' => ['The dual-confirmation window has expired.'],
                ]);
            }

            $column = $actor->id === $locked->seller_id ? 'seller_confirmed_at' : 'buyer_confirmed_at';
            $firstConfirmation = $locked->{$column} === null;

            if ($firstConfirmation) {
                $locked->forceFill([$column => now()])->save();
            }

            if ($locked->seller_confirmed_at === null || $locked->buyer_confirmed_at === null) {
                if ($firstConfirmation) {
                    $this->audit->log($actor, 'pointbid.transaction_confirmed_by_party', $locked, [
                        'marketplace_listing_id' => $locked->marketplace_listing_id,
                        'party' => $actor->id === $locked->seller_id ? 'seller' : 'buyer',
                    ]);
                }

                return false;
            }

            $this->finalize($locked, $actor);

            return true;
        });

        $transaction = $transaction->refresh()->load(['listing', 'seller', 'buyer', 'offer', 'ledgerEntries']);

        if ($becameConfirmed) {
            foreach ([$transaction->seller_id, $transaction->buyer_id] as $userId) {
                $this->notifications->notify(
                    $userId,
                    'pointbid.transaction_confirmed',
                    'Private sale confirmed',
                    'Both parties confirmed the sale of '.$transaction->listing->title.'.',
                    [
                        'marketplace_listing_id' => $transaction->marketplace_listing_id,
                        'pointbid_transaction_id' => $transaction->id,
                    ],
                );
            }
        }

        return $transaction;
    }

    public function cancel(User $actor, PointBidPrivateTransaction $transaction, string $reason = 'cancelled'): PointBidPrivateTransaction
    {
        if (! $transaction->isParticipant($actor)) {
            abort(403);
        }

        $this->cancelInternal($transaction, $actor, $reason, notify: true);

        return $transaction->refresh()->load(['listing', 'seller', 'buyer', 'offer', 'ledgerEntries']);
    }

    /**
     * Take the lot at the instant price. The seller published Buy Now as a firm
     * offer, so both sides are already agreed and the sale settles without the
     * dual-confirmation wait an auction win uses.
     */
    public function buyNow(User $buyer, PointBidAuction $auction): PointBidPrivateTransaction
    {
        $outcome = DB::transaction(function () use ($buyer, $auction): array {
            $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

            if ($locked === null) {
                abort(404);
            }

            if (! $locked->hasStarted()) {
                throw ValidationException::withMessages([
                    'auction' => ['This auction has not started yet.'],
                ]);
            }

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'auction' => ['This auction is closed.'],
                ]);
            }

            if (! $locked->hasBuyNow()) {
                throw ValidationException::withMessages([
                    'auction' => ['This auction has no Buy Now price.'],
                ]);
            }

            if (! $locked->buyNowAvailable()) {
                throw ValidationException::withMessages([
                    'auction' => ['A bid has reached the Buy Now price.'],
                ]);
            }

            $listing = MarketplaceListing::query()->lockForUpdate()->find($locked->marketplace_listing_id);

            if ($listing === null
                || ! $this->auctions->acceptsAuction($listing)
                || $listing->status !== MarketplaceListing::STATUS_ACTIVE
                || $listing->isExpired()) {
                throw ValidationException::withMessages([
                    'auction' => ['The listing is no longer open for purchase.'],
                ]);
            }

            if ($listing->isOwnedBy($buyer) || (int) $locked->seller_id === (int) $buyer->id) {
                throw ValidationException::withMessages([
                    'auction' => ['You cannot buy your own listing.'],
                ]);
            }

            if ($this->hasActiveForListing($listing)) {
                throw ValidationException::withMessages([
                    'auction' => ['This listing already has a transaction in progress.'],
                ]);
            }

            $price = (int) $locked->buy_now_price;

            $bid = PointBidAuctionBid::query()->create([
                'pointbid_auction_id' => $locked->id,
                'user_id' => $buyer->id,
                'amount' => $price,
                'kind' => PointBidAuctionBid::KIND_BUY_NOW,
                'status' => PointBidAuctionBid::STATUS_WON,
                'placed_at' => now(),
            ]);

            $bidderIds = PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->whereKeyNot($bid->id)
                ->distinct()
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->whereKeyNot($bid->id)
                ->whereIn('status', [PointBidAuctionBid::STATUS_ACTIVE, PointBidAuctionBid::STATUS_OUTBID])
                ->update(['status' => PointBidAuctionBid::STATUS_LOST]);

            $locked->forceFill([
                'status' => PointBidAuction::STATUS_CLOSED,
                'current_bid' => $price,
                'current_bid_id' => $bid->id,
                'winning_bid_id' => $bid->id,
                'winner_id' => $buyer->id,
                'bids_count' => (int) $locked->bids_count + 1,
                'closed_at' => now(),
                'ends_at' => now(),
                'close_reason' => PointBidAuction::CLOSE_BUY_NOW,
            ])->save();

            $listing->forceFill(['status' => MarketplaceListing::STATUS_RESERVED])->save();

            $transaction = PointBidPrivateTransaction::query()->create([
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'pointbid_auction_id' => $locked->id,
                'seller_id' => $locked->seller_id,
                'buyer_id' => $buyer->id,
                'status' => PointBidPrivateTransaction::STATUS_AWAITING,
                'final_price' => $price,
                'currency' => $locked->currency,
                'commission_bps' => max(0, min(10000, (int) config('atutu.pointbid.sale_commission_bps', 500))),
                'confirmation_deadline' => now(),
                'seller_confirmed_at' => now(),
                'buyer_confirmed_at' => now(),
            ]);

            $this->audit->log($buyer, 'pointbid.auction_bought_now', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'bid_id' => $bid->id,
                'amount' => $price,
                'transaction_id' => $transaction->id,
            ]);

            $this->finalize($transaction, $buyer);

            return [
                'transaction' => $transaction,
                'auction' => PointBidAuction::query()->find($locked->id),
                'listing_id' => $locked->marketplace_listing_id,
                'listing_title' => $listing->title,
                'seller_id' => $locked->seller_id,
                'buyer_id' => $buyer->id,
                'bidder_ids' => $bidderIds,
                'price' => $price,
            ];
        });

        $transaction = $outcome['transaction']->refresh()->load(['listing', 'seller', 'buyer', 'ledgerEntries']);

        $this->notifications->notify(
            $outcome['seller_id'],
            'pointbid.auction_bought_now',
            'Your listing sold',
            'A buyer used Buy Now on '.$outcome['listing_title'].'.',
            [
                'marketplace_listing_id' => $outcome['listing_id'],
                'pointbid_auction_id' => $transaction->pointbid_auction_id,
                'pointbid_transaction_id' => $transaction->id,
            ],
        );

        $this->notifications->notify(
            $outcome['buyer_id'],
            'pointbid.transaction_confirmed',
            'Purchase complete',
            'You bought '.$outcome['listing_title'].' for '.Money::format($outcome['price'], $transaction->currency).'.',
            [
                'marketplace_listing_id' => $outcome['listing_id'],
                'pointbid_transaction_id' => $transaction->id,
            ],
        );

        if ($outcome['auction'] !== null) {
            foreach ($outcome['bidder_ids'] as $bidderId) {
                $bidder = User::query()->find($bidderId);

                if ($bidder !== null) {
                    $this->gamification->recordAuction($bidder, $outcome['auction'], false);
                }
            }
        }

        return $transaction;
    }

    public function expireDue(): int    {
        $expired = 0;

        PointBidPrivateTransaction::query()
            ->where('status', PointBidPrivateTransaction::STATUS_AWAITING)
            ->whereNotNull('confirmation_deadline')
            ->where('confirmation_deadline', '<', now())
            ->orderBy('id')
            ->chunkById(50, function (Collection $transactions) use (&$expired): void {
                foreach ($transactions as $transaction) {
                    if ($this->cancelInternal($transaction, null, 'confirmation_expired', notify: true)) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    /**
     * @return Collection<int, PointBidPrivateTransaction>
     */
    public function forSeller(User $seller)
    {
        return PointBidPrivateTransaction::query()
            ->with(['listing.images', 'seller', 'buyer', 'offer'])
            ->where('seller_id', $seller->id)
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, PointBidPrivateTransaction>
     */
    public function forBuyer(User $buyer)
    {
        return PointBidPrivateTransaction::query()
            ->with(['listing.images', 'seller', 'buyer', 'offer'])
            ->where('buyer_id', $buyer->id)
            ->latest('id')
            ->get();
    }

    public function hasActiveForListing(MarketplaceListing $listing): bool
    {
        return PointBidPrivateTransaction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->whereIn('status', [
                PointBidPrivateTransaction::STATUS_AWAITING,
                PointBidPrivateTransaction::STATUS_CONFIRMED,
            ])
            ->exists();
    }

    private function finalize(PointBidPrivateTransaction $transaction, User $actor): void
    {
        $price = $transaction->final_price;

        if ($price === null) {
            throw ValidationException::withMessages([
                'transaction' => ['The agreed price is missing from this private transaction.'],
            ]);
        }

        if ($transaction->isConfirmed()) {
            return;
        }

        if ($price <= 0) {
            throw ValidationException::withMessages([
                'transaction' => ['The agreed price must be greater than zero.'],
            ]);
        }

        $commission = intdiv($price * max(0, min(10000, (int) $transaction->commission_bps)), 10000);
        $commission = max(0, min($price, $commission));
        $payout = $price - $commission;

        $listingForTitle = MarketplaceListing::query()->find($transaction->marketplace_listing_id);
        $label = $listingForTitle?->title ?? 'Private sale';

        $buyer = User::query()->findOrFail((int) $transaction->buyer_id);
        $seller = User::query()->findOrFail((int) $transaction->seller_id);

        // Buyer debit, seller payout and platform commission all route through
        // the ledger, so the private sale is no longer a points-only record.
        $this->wallets->debit(
            $buyer,
            $price,
            WalletTransaction::REASON_POINTBID_PURCHASE,
            $transaction,
            'Private sale: '.$label,
            [
                'purpose' => 'pointbid_private_transaction',
                'transaction_id' => $transaction->id,
                'listing_id' => $transaction->marketplace_listing_id,
                'seller_id' => $transaction->seller_id,
            ],
        );

        if ($payout > 0) {
            $this->wallets->credit(
                $seller,
                $payout,
                WalletTransaction::REASON_POINTBID_SALE,
                $transaction,
                'Private sale payout: '.$label,
                [
                    'purpose' => 'pointbid_private_sale',
                    'transaction_id' => $transaction->id,
                    'listing_id' => $transaction->marketplace_listing_id,
                    'buyer_id' => $transaction->buyer_id,
                ],
            );
        }

        $this->wallets->recordPointBidCommission(
            $commission,
            $transaction,
            'PointBid commission: '.$label,
            [
                'transaction_id' => $transaction->id,
                'listing_id' => $transaction->marketplace_listing_id,
            ],
        );

        Payment::query()->create([
            'user_id' => $transaction->buyer_id,
            'gateway' => 'wallet',
            'gateway_reference' => 'pointbid_'.strtoupper(bin2hex(random_bytes(10))),
            'amount' => $price,
            'currency' => (string) $transaction->currency,
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => 'Private sale: '.$label,
            'subject_type' => $transaction->getMorphClass(),
            'subject_id' => $transaction->id,
            'metadata' => [
                'purpose' => 'pointbid_private_transaction',
                'transaction_id' => $transaction->id,
                'listing_id' => $transaction->marketplace_listing_id,
                'commission_amount' => $commission,
                'commission_bps' => (int) $transaction->commission_bps,
                'seller_payout' => $payout,
            ],
            'paid_at' => now(),
        ]);

        $transaction->forceFill([
            'status' => PointBidPrivateTransaction::STATUS_CONFIRMED,
            'confirmed_at' => now(),
            'commission_amount' => $commission,
        ])->save();

        PointBidHiddenPriceEntry::query()->create([
            'pointbid_private_transaction_id' => $transaction->id,
            'kind' => PointBidHiddenPriceEntry::KIND_RECORDED,
            'price' => $price,
            'currency' => $transaction->currency,
            'recorded_by' => $actor->id,
            'created_at' => now(),
        ]);

        $listing = MarketplaceListing::query()->lockForUpdate()->find($transaction->marketplace_listing_id);

        if ($listing !== null) {
            $listing->forceFill([
                'status' => MarketplaceListing::STATUS_SOLD,
                'sold_at' => now(),
            ])->save();

            $this->declineCompetingOffers($listing, (int) $transaction->pointbid_private_offer_id);
        }

        if ($transaction->pointbid_private_offer_id !== null) {
            PointBidPrivateOffer::query()
                ->whereKey($transaction->pointbid_private_offer_id)
                ->update(['status' => PointBidPrivateOffer::STATUS_COMPLETED]);
        }

        $this->predictions->settleForTransaction($transaction);

        if ($transaction->pointbid_auction_id !== null) {
            $auction = PointBidAuction::query()->find($transaction->pointbid_auction_id);

            if ($auction !== null) {
                $this->auctions->markSettled($auction, $actor);
            }
        }

        $this->audit->log($actor, 'pointbid.transaction_finalized', $transaction, [
            'marketplace_listing_id' => $transaction->marketplace_listing_id,
            'commission_bps' => $transaction->commission_bps,
        ]);
    }

    private function cancelInternal(
        PointBidPrivateTransaction $transaction,
        ?User $actor,
        string $reason,
        bool $notify,
    ): bool {
        $outcome = DB::transaction(function () use ($transaction, $actor, $reason): ?array {
            $locked = PointBidPrivateTransaction::query()->lockForUpdate()->find($transaction->id);

            if ($locked === null || ! $locked->isAwaitingConfirmation()) {
                return null;
            }

            $isExpiry = $reason === 'confirmation_expired';

            $locked->forceFill([
                'status' => $isExpiry
                    ? PointBidPrivateTransaction::STATUS_EXPIRED
                    : PointBidPrivateTransaction::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ])->save();

            if ($locked->pointbid_private_offer_id !== null) {
                $offerStatus = $actor !== null && $actor->id === $locked->buyer_id
                    ? PointBidPrivateOffer::STATUS_WITHDRAWN
                    : PointBidPrivateOffer::STATUS_DECLINED;

                PointBidPrivateOffer::query()
                    ->whereKey($locked->pointbid_private_offer_id)
                    ->update(['status' => $offerStatus, 'withdrawn_at' => $offerStatus === PointBidPrivateOffer::STATUS_WITHDRAWN ? now() : null]);
            }

            $listing = MarketplaceListing::query()->lockForUpdate()->find($locked->marketplace_listing_id);

            if ($listing !== null
                && $listing->status === MarketplaceListing::STATUS_RESERVED
                && ! $listing->isExpired()) {
                $listing->forceFill(['status' => MarketplaceListing::STATUS_ACTIVE])->save();
            }

            if ($listing !== null) {
                $this->predictions->voidForListing($listing, $isExpiry ? 'confirmation_expired' : 'transaction_cancelled');
            }

            if ($locked->pointbid_auction_id !== null) {
                $auction = PointBidAuction::query()->find($locked->pointbid_auction_id);

                if ($auction !== null) {
                    $this->auctions->markCancelled($auction, PointBidAuction::CLOSE_TRANSACTION_CANCELLED);
                }
            }

            $this->audit->log($actor, 'pointbid.transaction_cancelled', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'reason' => $reason,
            ]);

            return [
                'seller_id' => $locked->seller_id,
                'buyer_id' => $locked->buyer_id,
                'listing_id' => $locked->marketplace_listing_id,
                'transaction_id' => $locked->id,
                'expired' => $isExpiry,
            ];
        });

        if ($outcome === null) {
            return false;
        }

        if ($notify) {
            foreach ([$outcome['seller_id'], $outcome['buyer_id']] as $userId) {
                $this->notifications->notify(
                    $userId,
                    'pointbid.transaction_cancelled',
                    $outcome['expired'] ? 'Private sale confirmation expired' : 'Private sale cancelled',
                    $outcome['expired']
                        ? 'The dual-confirmation window closed without both confirmations. Prediction stakes were refunded.'
                        : 'The private sale did not complete. Prediction stakes were refunded.',
                    [
                        'marketplace_listing_id' => $outcome['listing_id'],
                        'pointbid_transaction_id' => $outcome['transaction_id'],
                    ],
                );
            }
        }

        return true;
    }

    private function declineCompetingOffers(MarketplaceListing $listing, int $exceptOfferId): void
    {
        $offers = PointBidPrivateOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', PointBidPrivateOffer::STATUS_PENDING)
            ->whereKeyNot($exceptOfferId)
            ->get();

        foreach ($offers as $offer) {
            $offer->forceFill(['status' => PointBidPrivateOffer::STATUS_DECLINED])->save();

            $this->notifications->notify(
                $offer->user_id,
                'pointbid.offer_declined',
                'Sealed offer declined',
                'Another sealed offer was chosen for '.$listing->title.'.',
                [
                    'marketplace_listing_id' => $listing->id,
                    'pointbid_offer_id' => $offer->id,
                ],
            );
        }

        $publicOffers = MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', MarketplaceOffer::STATUS_PENDING)
            ->get();

        foreach ($publicOffers as $offer) {
            $offer->forceFill(['status' => MarketplaceOffer::STATUS_DECLINED])->save();
        }
    }
}
