<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SealedOfferService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PointBidAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(User $buyer, MarketplaceListing $listing, array $attributes): PointBidPrivateOffer
    {
        if (! $listing->isPrivate()) {
            throw ValidationException::withMessages([
                'listing' => ['Sealed offers are only accepted on private-mode listings.'],
            ]);
        }

        if ($listing->isOwnedBy($buyer)) {
            throw ValidationException::withMessages([
                'listing' => ['You cannot make an offer on your own listing.'],
            ]);
        }

        if (! $listing->isOpen()) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is no longer accepting sealed offers.'],
            ]);
        }

        $pending = PointBidPrivateOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('user_id', $buyer->id)
            ->where('status', PointBidPrivateOffer::STATUS_PENDING)
            ->exists();

        if ($pending) {
            throw ValidationException::withMessages([
                'offer' => ['You already have a sealed offer awaiting the seller.'],
            ]);
        }

        $offer = DB::transaction(function () use ($buyer, $listing, $attributes): PointBidPrivateOffer {
            $offer = PointBidPrivateOffer::query()->create([
                'marketplace_listing_id' => $listing->id,
                'user_id' => $buyer->id,
                'amount' => (int) $attributes['amount'],
                'currency' => strtoupper((string) ($attributes['currency'] ?? $listing->currency)),
                'message' => isset($attributes['message']) ? trim((string) $attributes['message']) : null,
                'status' => PointBidPrivateOffer::STATUS_PENDING,
            ]);

            MarketplaceListing::query()->whereKey($listing->id)->increment('offers_count');

            $this->audit->log($buyer, 'pointbid.offer_submitted', $offer, [
                'marketplace_listing_id' => $listing->id,
            ]);

            return $offer;
        });

        $this->notifications->notify(
            $listing->user_id,
            'pointbid.offer_received',
            'New sealed offer',
            $buyer->displayName().' submitted a sealed offer for '.$listing->title.'.',
            [
                'marketplace_listing_id' => $listing->id,
                'pointbid_offer_id' => $offer->id,
            ],
        );

        return $offer->refresh()->load(['listing', 'buyer']);
    }

    public function withdraw(User $buyer, PointBidPrivateOffer $offer): PointBidPrivateOffer
    {
        if ($offer->user_id !== $buyer->id) {
            abort(403);
        }

        if (! $offer->isPending()) {
            throw ValidationException::withMessages([
                'offer' => ['Only a pending sealed offer can be withdrawn.'],
            ]);
        }

        $offer->forceFill([
            'status' => PointBidPrivateOffer::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
        ])->save();

        $this->audit->log($buyer, 'pointbid.offer_withdrawn', $offer, [
            'marketplace_listing_id' => $offer->marketplace_listing_id,
        ]);

        $this->notifications->notify(
            $offer->listing->user_id,
            'pointbid.offer_withdrawn',
            'Sealed offer withdrawn',
            'A buyer withdrew their sealed offer on '.$offer->listing->title.'.',
            [
                'marketplace_listing_id' => $offer->marketplace_listing_id,
                'pointbid_offer_id' => $offer->id,
            ],
        );

        return $offer->refresh()->load(['listing', 'buyer']);
    }

    public function select(User $seller, MarketplaceListing $listing, PointBidPrivateOffer $offer): PointBidPrivateTransaction
    {
        if (! $listing->isOwnedBy($seller)) {
            abort(403);
        }

        if (! $listing->isPrivate()) {
            throw ValidationException::withMessages([
                'listing' => ['Only private-mode listings use sealed offer selection.'],
            ]);
        }

        if (PointBidAuction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', PointBidAuction::STATUS_OPEN)
            ->exists()) {
            throw ValidationException::withMessages([
                'listing' => ['An auction is running on this listing. Wait for it to close before selecting an offer.'],
            ]);
        }

        if ($offer->marketplace_listing_id !== $listing->id) {
            throw ValidationException::withMessages([
                'offer' => ['That sealed offer does not belong to this listing.'],
            ]);
        }

        if (! $offer->isPending()) {
            throw ValidationException::withMessages([
                'offer' => ['This sealed offer is no longer pending.'],
            ]);
        }

        $active = PointBidPrivateTransaction::query()
            ->where('marketplace_listing_id', $listing->id)
            ->whereIn('status', [
                PointBidPrivateTransaction::STATUS_AWAITING,
                PointBidPrivateTransaction::STATUS_CONFIRMED,
            ])
            ->exists();

        if ($active) {
            throw ValidationException::withMessages([
                'listing' => ['This listing already has a private transaction in progress.'],
            ]);
        }

        $transaction = DB::transaction(function () use ($seller, $listing, $offer): PointBidPrivateTransaction {
            $locked = MarketplaceListing::query()->lockForUpdate()->find($listing->id);

            if ($locked === null || ! $locked->isOpen()) {
                throw ValidationException::withMessages([
                    'listing' => ['This listing is no longer accepting offers.'],
                ]);
            }

            $offer->forceFill([
                'status' => PointBidPrivateOffer::STATUS_SELECTED,
                'selected_at' => now(),
            ])->save();

            $locked->forceFill(['status' => MarketplaceListing::STATUS_RESERVED])->save();

            $transaction = PointBidPrivateTransaction::query()->create([
                'marketplace_listing_id' => $locked->id,
                'pointbid_private_offer_id' => $offer->id,
                'seller_id' => $locked->user_id,
                'buyer_id' => $offer->user_id,
                'status' => PointBidPrivateTransaction::STATUS_AWAITING,
                'final_price' => $offer->amount,
                'currency' => $offer->currency,
                'commission_bps' => max(0, min(10000, (int) config('atutu.pointbid.sale_commission_bps', 500))),
                'confirmation_deadline' => now()->addHours(
                    max(1, (int) config('atutu.pointbid.confirmation_window_hours', 72)),
                ),
            ]);

            $this->audit->log($seller, 'pointbid.offer_selected', $transaction, [
                'marketplace_listing_id' => $locked->id,
                'pointbid_offer_id' => $offer->id,
                'buyer_id' => $offer->user_id,
            ]);

            return $transaction;
        });

        $this->notifications->notify(
            $offer->user_id,
            'pointbid.offer_selected',
            'Your sealed offer was selected',
            'The seller selected your offer for '.$listing->title.'. Confirm to complete the dual-confirmation sale.',
            [
                'marketplace_listing_id' => $listing->id,
                'pointbid_transaction_id' => $transaction->id,
            ],
        );

        return $transaction->refresh()->load(['listing', 'seller', 'buyer', 'offer']);
    }

    /**
     * @return Collection<int, PointBidPrivateOffer>
     */
    public function forListing(MarketplaceListing $listing)
    {
        return PointBidPrivateOffer::query()
            ->with('buyer')
            ->where('marketplace_listing_id', $listing->id)
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, PointBidPrivateOffer>
     */
    public function sentBy(User $buyer)
    {
        return PointBidPrivateOffer::query()
            ->with(['listing.images', 'buyer'])
            ->where('user_id', $buyer->id)
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, PointBidPrivateOffer>
     */
    public function receivedBy(User $seller)
    {
        return PointBidPrivateOffer::query()
            ->with(['listing.images', 'buyer'])
            ->whereHas('listing', fn ($query) => $query->where('user_id', $seller->id))
            ->latest('id')
            ->get();
    }
}
