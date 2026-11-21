<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Marketplace\Models\MarketplaceFavorite;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuctionService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PointBidAuditService $audit,
        private readonly GamificationService $gamification,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $seller, MarketplaceListing $listing, array $attributes): PointBidAuction
    {
        if (! $this->acceptsAuction($listing)) {
            throw ValidationException::withMessages([
                'listing' => ['Auctions are only available on private-mode listings.'],
            ]);
        }

        if (! $listing->isOwnedBy($seller)) {
            abort(403);
        }

        if ($listing->listing_type !== MarketplaceListing::TYPE_SELL) {
            throw ValidationException::withMessages([
                'listing' => ['Only sell listings can run an auction.'],
            ]);
        }

        if (in_array($listing->status, [
            MarketplaceListing::STATUS_SOLD,
            MarketplaceListing::STATUS_PAUSED,
            MarketplaceListing::STATUS_EXPIRED,
        ], true) || $listing->isExpired()) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is no longer open for an auction.'],
            ]);
        }

        if ($this->hasOpenForListing($listing)) {
            throw ValidationException::withMessages([
                'listing' => ['This listing already has an open auction.'],
            ]);
        }

        if (PointBidPrivateTransaction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->whereIn('status', [
                PointBidPrivateTransaction::STATUS_AWAITING,
                PointBidPrivateTransaction::STATUS_CONFIRMED,
            ])
            ->exists()) {
            throw ValidationException::withMessages([
                'listing' => ['This listing already has a private transaction in progress.'],
            ]);
        }

        $startingBid = (int) $attributes['starting_bid'];
        $minIncrement = max(1, (int) ($attributes['min_increment'] ?? config('atutu.pointbid.auction_min_increment', 1000)));

        $reserve = $attributes['reserve_price'] ?? null;
        $reserve = $reserve === null || $reserve === '' ? null : (int) $reserve;

        if ($reserve !== null && $reserve < $startingBid) {
            throw ValidationException::withMessages([
                'reserve_price' => ['The reserve price cannot be lower than the starting bid.'],
            ]);
        }

        $buyNow = $attributes['buy_now_price'] ?? null;
        $buyNow = $buyNow === null || $buyNow === '' ? null : (int) $buyNow;
        $allowBuyNow = $buyNow !== null && (bool) ($attributes['allow_buy_now'] ?? true);

        if ($buyNow !== null && $buyNow <= $startingBid) {
            throw ValidationException::withMessages([
                'buy_now_price' => ['The Buy Now price must be above the starting bid.'],
            ]);
        }

        if ($buyNow !== null && ! (bool) config('atutu.pointbid.buy_now_enabled', true)) {
            throw ValidationException::withMessages([
                'buy_now_price' => ['Buy Now is disabled on this platform.'],
            ]);
        }

        [$startsAt, $endsAt] = $this->window($listing, $attributes['starts_at'] ?? null, $attributes['ends_at'] ?? null);

        $auction = DB::transaction(function () use ($seller, $listing, $startingBid, $minIncrement, $reserve, $buyNow, $allowBuyNow, $startsAt, $endsAt): PointBidAuction {
            $auction = PointBidAuction::query()->create([
                'marketplace_listing_id' => $listing->id,
                'seller_id' => $seller->id,
                'status' => PointBidAuction::STATUS_OPEN,
                'currency' => $listing->currency ?: config('atutu.pointbid.currency', 'MMK'),
                'starting_bid' => $startingBid,
                'min_increment' => $minIncrement,
                'reserve_price' => $reserve,
                'buy_now_price' => $buyNow,
                'allow_buy_now' => $allowBuyNow,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'bids_count' => 0,
                'extension_count' => 0,
            ]);

            $this->audit->log($seller, 'pointbid.auction_created', $auction, [
                'marketplace_listing_id' => $listing->id,
                'starting_bid' => $startingBid,
                'min_increment' => $minIncrement,
                'has_reserve' => $reserve !== null,
                'buy_now_price' => $buyNow,
                'ends_at' => $endsAt->toIso8601String(),
            ]);

            return $auction;
        });

        return $auction->refresh()->load(['listing', 'seller']);
    }

    public function bid(User $user, PointBidAuction $auction, int $amount): PointBidAuctionBid
    {
        [$bid, $outbidUserId, $listingTitle] = DB::transaction(function () use ($user, $auction, $amount): array {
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

            $listing = MarketplaceListing::query()->find($locked->marketplace_listing_id);

            if ($listing === null
                || ! $this->acceptsAuction($listing)
                || $listing->status !== MarketplaceListing::STATUS_ACTIVE
                || $listing->isExpired()) {
                throw ValidationException::withMessages([
                    'auction' => ['The listing is no longer accepting bids.'],
                ]);
            }

            if ($listing->isOwnedBy($user)) {
                throw ValidationException::withMessages([
                    'amount' => ['You cannot bid on your own auction.'],
                ]);
            }

            $alreadyLeading = PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->where('user_id', $user->id)
                ->where('status', PointBidAuctionBid::STATUS_ACTIVE)
                ->exists();

            if ($alreadyLeading) {
                throw ValidationException::withMessages([
                    'amount' => ['You are already the highest bidder.'],
                ]);
            }

            $minimum = $locked->minimumNextBid();

            if ($amount < $minimum) {
                throw ValidationException::withMessages([
                    'amount' => ['Bid at least '.Money::format($minimum, $locked->currency).'.'],
                ]);
            }

            if ($locked->blocksBidAt($amount)) {
                throw ValidationException::withMessages([
                    'amount' => ['Use Buy Now to take the lot at '.Money::format((int) $locked->buy_now_price, $locked->currency).'.'],
                ]);
            }

            $previousLeaderId = $locked->current_bid_id;

            $bid = PointBidAuctionBid::query()->create([
                'pointbid_auction_id' => $locked->id,
                'user_id' => $user->id,
                'amount' => $amount,
                'kind' => PointBidAuctionBid::KIND_BID,
                'status' => PointBidAuctionBid::STATUS_ACTIVE,
                'placed_at' => now(),
            ]);

            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->whereKeyNot($bid->id)
                ->whereIn('status', [PointBidAuctionBid::STATUS_ACTIVE, PointBidAuctionBid::STATUS_OUTBID])
                ->update(['status' => PointBidAuctionBid::STATUS_OUTBID]);

            [$endsAt, $extensions] = $this->antiSnipeEnd($locked);

            $locked->forceFill([
                'current_bid' => $amount,
                'current_bid_id' => $bid->id,
                'bids_count' => (int) $locked->bids_count + 1,
                'extension_count' => (int) $locked->extension_count + $extensions,
                'ends_at' => $endsAt,
            ])->save();

            $this->audit->log($user, 'pointbid.auction_bid_placed', $locked, [
                'bid_id' => $bid->id,
                'amount' => $amount,
                'extended' => $extensions > 0,
            ]);

            $outbidUserId = $previousLeaderId === null
                ? null
                : (int) (PointBidAuctionBid::query()->whereKey($previousLeaderId)->value('user_id') ?? 0);

            return [$bid, $outbidUserId, $listing->title];
        });

        if ($outbidUserId !== null && $outbidUserId > 0 && $outbidUserId !== $user->id) {
            $this->notifications->notify(
                $outbidUserId,
                'pointbid.auction_outbid',
                'You have been outbid',
                'Someone placed a higher bid on '.$listingTitle.'.',
                [
                    'marketplace_listing_id' => $auction->marketplace_listing_id,
                    'pointbid_auction_id' => $auction->id,
                ],
            );
        }

        return $bid->refresh()->load(['user', 'auction']);
    }

    public function closeDue(): int
    {
        $closed = 0;

        PointBidAuction::query()
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->orderBy('id')
            ->chunkById(25, function ($auctions) use (&$closed): void {
                foreach ($auctions as $auction) {
                    if ($this->closeOne($auction)) {
                        $closed++;
                    }
                }
            });

        return $closed;
    }

    public function cancel(User $actor, PointBidAuction $auction): PointBidAuction
    {
        $outcome = DB::transaction(function () use ($actor, $auction): array {
            $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

            if ($locked === null) {
                abort(404);
            }

            if (! $actor->isAdmin() && (int) $locked->seller_id !== (int) $actor->id) {
                abort(403);
            }

            if ($locked->status !== PointBidAuction::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'auction' => ['Only an open auction can be cancelled.'],
                ]);
            }

            if (! $actor->isAdmin() && (int) $locked->bids_count > 0) {
                throw ValidationException::withMessages([
                    'auction' => ['An auction with bids cannot be cancelled by the seller.'],
                ]);
            }

            $bidderIds = PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->distinct()
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->whereIn('status', [PointBidAuctionBid::STATUS_ACTIVE, PointBidAuctionBid::STATUS_OUTBID])
                ->update(['status' => PointBidAuctionBid::STATUS_VOIDED]);

            $locked->forceFill([
                'status' => PointBidAuction::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'closed_at' => now(),
                'close_reason' => $actor->isAdmin()
                    ? PointBidAuction::CLOSE_CANCELLED_BY_ADMIN
                    : PointBidAuction::CLOSE_CANCELLED_BY_SELLER,
            ])->save();

            $this->audit->log($actor, 'pointbid.auction_cancelled', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'bids_count' => (int) $locked->bids_count,
            ]);

            return [
                'bidder_ids' => $bidderIds,
                'listing_id' => $locked->marketplace_listing_id,
                'auction_id' => $locked->id,
            ];
        });

        foreach ($outcome['bidder_ids'] as $bidderId) {
            $this->notifications->notify(
                $bidderId,
                'pointbid.auction_cancelled',
                'Auction cancelled',
                'The auction was cancelled before it closed.',
                [
                    'marketplace_listing_id' => $outcome['listing_id'],
                    'pointbid_auction_id' => $outcome['auction_id'],
                ],
            );
        }

        return $auction->refresh()->load(['listing', 'seller']);
    }

    public function voidOpenForListing(MarketplaceListing $listing, string $reason): int
    {
        $voided = 0;

        PointBidAuction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->orderBy('id')
            ->get()
            ->each(function (PointBidAuction $auction) use ($reason, &$voided): void {
                DB::transaction(function () use ($auction, $reason): void {
                    $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

                    if ($locked === null || $locked->status !== PointBidAuction::STATUS_OPEN) {
                        return;
                    }

                    $this->voidOne($locked, $reason);
                });

                $voided++;
            });

        return $voided;
    }

    public function markSettled(PointBidAuction $auction, ?User $actor = null): void
    {
        $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

        if ($locked === null || $locked->status !== PointBidAuction::STATUS_CLOSED) {
            return;
        }

        $locked->forceFill([
            'status' => PointBidAuction::STATUS_SETTLED,
            'settled_at' => now(),
        ])->save();

        $this->audit->log($actor, 'pointbid.auction_settled', $locked, [
            'marketplace_listing_id' => $locked->marketplace_listing_id,
        ]);
    }

    public function markCancelled(PointBidAuction $auction, string $reason): void
    {
        $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

        if ($locked === null || $locked->isSettled()) {
            return;
        }

        $locked->forceFill([
            'status' => PointBidAuction::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'closed_at' => $locked->closed_at ?? now(),
            'close_reason' => $reason,
        ])->save();

        $this->audit->log(null, 'pointbid.auction_cancelled', $locked, [
            'marketplace_listing_id' => $locked->marketplace_listing_id,
            'reason' => $reason,
        ]);
    }

    public function hasOpenForListing(MarketplaceListing $listing): bool
    {
        return PointBidAuction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->exists();
    }

    /**
     * @return Collection<int, PointBidAuction>
     */
    public function forListing(MarketplaceListing $listing)
    {
        return PointBidAuction::query()
            ->with(['winner', 'currentBid.user'])
            ->where('marketplace_listing_id', $listing->id)
            ->latest('id')
            ->get();
    }

    /**
     * Private-mode listings always take an auction. Public listings only do when
     * the platform opens them, because a public lot sells without the sealed
     * offer round that private mode runs alongside the auction.
     */
    public function acceptsAuction(MarketplaceListing $listing): bool
    {
        return $listing->isPrivate()
            || (bool) config('atutu.pointbid.auctions_allow_public_listings', true);
    }

    /**
     * Warn the watchers once when a lot is about to hammer home.
     */
    public function notifyEndingSoon(): int
    {
        $window = max(0, (int) config('atutu.pointbid.ending_notice_seconds', 900));

        if ($window === 0) {
            return 0;
        }

        $notified = 0;
        $until = now()->addSeconds($window);

        PointBidAuction::query()
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->whereNull('ending_notice_sent_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->where('ends_at', '<=', $until)
            ->orderBy('id')
            ->chunkById(50, function (Collection $auctions) use (&$notified): void {
                foreach ($auctions as $auction) {
                    $watchers = $this->watcherIds($auction);

                    $auction->forceFill(['ending_notice_sent_at' => now()])->save();

                    foreach ($watchers as $userId) {
                        $this->notifications->notify(
                            $userId,
                            'pointbid.auction_ending_soon',
                            'An auction you watch is closing',
                            'Bidding on a watched lot closes within '.max(1, (int) round($auction->ends_at->diffInSeconds(now()) / 60)).' minutes.',
                            [
                                'marketplace_listing_id' => $auction->marketplace_listing_id,
                                'pointbid_auction_id' => $auction->id,
                            ],
                        );
                    }

                    $notified++;
                }
            });

        return $notified;
    }

    /**
     * Watchers are the members who favourited the lot's listing.
     *
     * @return list<int>
     */
    public function watcherIds(PointBidAuction $auction): array
    {
        return MarketplaceFavorite::query()
            ->where('marketplace_listing_id', $auction->marketplace_listing_id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function isWatching(User $user, PointBidAuction $auction): bool
    {
        return MarketplaceFavorite::query()
            ->where('marketplace_listing_id', $auction->marketplace_listing_id)
            ->where('user_id', $user->id)
            ->exists();
    }

    private function closeOne(PointBidAuction $auction): bool
    {
        $outcome = DB::transaction(function () use ($auction): ?array {
            $locked = PointBidAuction::query()->lockForUpdate()->find($auction->id);

            if ($locked === null
                || $locked->status !== PointBidAuction::STATUS_OPEN
                || $locked->ends_at === null
                || $locked->ends_at->isFuture()) {
                return null;
            }

            $listing = MarketplaceListing::query()->lockForUpdate()->find($locked->marketplace_listing_id);

            if ($listing === null
                || ! $this->acceptsAuction($listing)
                || ! in_array($listing->status, [MarketplaceListing::STATUS_ACTIVE, MarketplaceListing::STATUS_RESERVED], true)
                || $listing->isExpired()) {
                $this->voidOne($locked, PointBidAuction::CLOSE_LISTING_UNAVAILABLE);

                return $this->voidedOutcome($locked);
            }

            if ($locked->current_bid_id === null || $locked->current_bid === null) {
                $this->voidOne($locked, PointBidAuction::CLOSE_NO_BIDS);

                return $this->voidedOutcome($locked);
            }

            $winning = PointBidAuctionBid::query()->find($locked->current_bid_id);

            if ($winning === null) {
                $this->voidOne($locked, PointBidAuction::CLOSE_NO_BIDS);

                return $this->voidedOutcome($locked);
            }

            if (! $locked->reserveMet((int) $locked->current_bid)) {
                $this->voidOne($locked, PointBidAuction::CLOSE_RESERVE_NOT_MET);

                return $this->voidedOutcome($locked);
            }

            $activeTransaction = PointBidPrivateTransaction::query()
                ->where('marketplace_listing_id', $locked->marketplace_listing_id)
                ->whereIn('status', [
                    PointBidPrivateTransaction::STATUS_AWAITING,
                    PointBidPrivateTransaction::STATUS_CONFIRMED,
                ])
                ->exists();

            if ($activeTransaction) {
                $this->voidOne($locked, PointBidAuction::CLOSE_LISTING_UNAVAILABLE);

                return $this->voidedOutcome($locked);
            }

            $bidderIds = PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->distinct()
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $locked->id)
                ->whereKeyNot($winning->id)
                ->whereIn('status', [PointBidAuctionBid::STATUS_ACTIVE, PointBidAuctionBid::STATUS_OUTBID])
                ->update(['status' => PointBidAuctionBid::STATUS_LOST]);

            $winning->forceFill(['status' => PointBidAuctionBid::STATUS_WON])->save();

            $locked->forceFill([
                'status' => PointBidAuction::STATUS_CLOSED,
                'closed_at' => now(),
                'winning_bid_id' => $winning->id,
                'winner_id' => $winning->user_id,
                'close_reason' => PointBidAuction::CLOSE_SOLD,
            ])->save();

            $listing->forceFill(['status' => MarketplaceListing::STATUS_RESERVED])->save();

            $transaction = PointBidPrivateTransaction::query()->create([
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'pointbid_private_offer_id' => null,
                'pointbid_auction_id' => $locked->id,
                'seller_id' => $locked->seller_id,
                'buyer_id' => $winning->user_id,
                'status' => PointBidPrivateTransaction::STATUS_AWAITING,
                'final_price' => $winning->amount,
                'currency' => $locked->currency,
                'commission_bps' => max(0, min(10000, (int) config('atutu.pointbid.sale_commission_bps', 500))),
                'confirmation_deadline' => now()->addHours(
                    max(1, (int) config('atutu.pointbid.confirmation_window_hours', 72)),
                ),
            ]);

            $this->audit->log(null, 'pointbid.auction_closed', $locked, [
                'marketplace_listing_id' => $locked->marketplace_listing_id,
                'winning_bid_id' => $winning->id,
                'bids_count' => (int) $locked->bids_count,
                'transaction_id' => $transaction->id,
            ]);

            return [
                'type' => 'closed',
                'auction_id' => $locked->id,
                'listing_id' => $locked->marketplace_listing_id,
                'listing_title' => $listing->title,
                'seller_id' => $locked->seller_id,
                'winner_id' => $winning->user_id,
                'bidder_ids' => $bidderIds,
            ];
        });

        if ($outcome === null) {
            return false;
        }

        if (($outcome['type'] ?? null) === 'void') {
            if (($outcome['highest_user_id'] ?? null) !== null) {
                $this->notifications->notify(
                    $outcome['highest_user_id'],
                    'pointbid.auction_voided',
                    'Auction ended without a winner',
                    'The auction ended without a winning bid. The listing remains open.',
                    [
                        'marketplace_listing_id' => $outcome['listing_id'],
                        'pointbid_auction_id' => $outcome['auction_id'],
                    ],
                );
            }

            return true;
        }

        $this->notifications->notify(
            $outcome['winner_id'],
            'pointbid.auction_won',
            'You won the auction',
            'Confirm the sale to complete your purchase of '.$outcome['listing_title'].'.',
            [
                'marketplace_listing_id' => $outcome['listing_id'],
                'pointbid_auction_id' => $outcome['auction_id'],
            ],
        );

        $this->notifications->notify(
            $outcome['seller_id'],
            'pointbid.auction_closed',
            'Your auction closed',
            'A winning bid was placed for '.$outcome['listing_title'].'. Wait for the buyer to confirm.',
            [
                'marketplace_listing_id' => $outcome['listing_id'],
                'pointbid_auction_id' => $outcome['auction_id'],
            ],
        );

        $auction = PointBidAuction::query()->find($outcome['auction_id']);

        if ($auction !== null) {
            $users = User::query()
                ->whereIn('id', $outcome['bidder_ids'])
                ->get()
                ->keyBy('id');

            foreach ($outcome['bidder_ids'] as $bidderId) {
                $user = $users->get($bidderId);

                if ($user !== null) {
                    $this->gamification->recordAuction($user, $auction, $bidderId === (int) $outcome['winner_id']);
                }
            }
        }

        return true;
    }

    /**
     * @return array{type: string, auction_id: int, listing_id: int, highest_user_id: int|null}
     */
    private function voidedOutcome(PointBidAuction $auction): array
    {
        return [
            'type' => 'void',
            'auction_id' => $auction->id,
            'listing_id' => $auction->marketplace_listing_id,
            'highest_user_id' => $this->highestBidderId($auction),
        ];
    }

    private function highestBidderId(PointBidAuction $auction): ?int
    {
        if ($auction->current_bid_id === null) {
            return null;
        }

        $userId = PointBidAuctionBid::query()->whereKey($auction->current_bid_id)->value('user_id');

        return $userId === null ? null : (int) $userId;
    }

    private function voidOne(PointBidAuction $auction, string $reason): void
    {
        PointBidAuctionBid::query()
            ->where('pointbid_auction_id', $auction->id)
            ->whereIn('status', [PointBidAuctionBid::STATUS_ACTIVE, PointBidAuctionBid::STATUS_OUTBID])
            ->update(['status' => PointBidAuctionBid::STATUS_VOIDED]);

        $auction->forceFill([
            'status' => PointBidAuction::STATUS_VOIDED,
            'closed_at' => now(),
            'close_reason' => $reason,
        ])->save();

        $this->audit->log(null, 'pointbid.auction_voided', $auction, [
            'marketplace_listing_id' => $auction->marketplace_listing_id,
            'reason' => $reason,
        ]);
    }

    /**
     * @return array{0: Carbon, 1: int}
     */
    private function antiSnipeEnd(PointBidAuction $auction): array
    {
        $window = max(0, (int) config('atutu.pointbid.auction_anti_snipe_seconds', 120));
        $maxExtensions = max(0, (int) config('atutu.pointbid.auction_max_extensions', 10));
        $endsAt = $auction->ends_at->copy();

        if ($window === 0 || (int) $auction->extension_count >= $maxExtensions) {
            return [$endsAt, 0];
        }

        $candidate = now()->addSeconds($window);

        if ($candidate->lessThanOrEqualTo($endsAt)) {
            return [$endsAt, 0];
        }

        return [$candidate, 1];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(MarketplaceListing $listing, mixed $startsAtValue, mixed $endsAtValue): array
    {
        $minMinutes = max(1, (int) config('atutu.pointbid.auction_min_duration_minutes', 10));
        $maxDays = max(1, (int) config('atutu.pointbid.auction_max_duration_days', 30));

        try {
            $startsAt = $startsAtValue === null || $startsAtValue === ''
                ? now()
                : Carbon::parse((string) $startsAtValue);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'starts_at' => ['Provide a valid start time.'],
            ]);
        }

        if ($startsAt->isPast()) {
            $startsAt = now();
        }

        try {
            $endsAt = $endsAtValue === null || $endsAtValue === ''
                ? now()->addDay()
                : Carbon::parse((string) $endsAtValue);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'ends_at' => ['Provide a valid closing time.'],
            ]);
        }

        $maxEnd = now()->addDays($maxDays);

        if ($endsAt->greaterThan($maxEnd)) {
            $endsAt = $maxEnd;
        }

        if ($listing->expires_at !== null && $endsAt->greaterThan($listing->expires_at)) {
            $endsAt = $listing->expires_at->copy();
        }

        if ($endsAt->lessThan($startsAt->copy()->addMinutes($minMinutes))) {
            throw ValidationException::withMessages([
                'ends_at' => ['The auction must run for at least '.$minMinutes.' minutes inside the listing expiry.'],
            ]);
        }

        return [$startsAt, $endsAt];
    }
}
