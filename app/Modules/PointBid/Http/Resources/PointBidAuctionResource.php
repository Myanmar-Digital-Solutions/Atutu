<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The reserve price stays encrypted; clients only learn whether it was met.
 *
 * @mixin PointBidAuction
 */
class PointBidAuctionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $myBid = $this->resource->getAttribute('my_bid');
        $leadingBid = $this->relationLoaded('currentBid') ? $this->currentBid : null;
        $isSeller = $viewer !== null && (int) $viewer->id === (int) $this->seller_id;
        $isLeading = $viewer !== null
            && $leadingBid !== null
            && (int) $leadingBid->user_id === (int) $viewer->id;

        return [
            'id' => $this->id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'status' => $this->status,
            'currency' => $this->currency,
            'starting_bid' => (int) $this->starting_bid,
            'min_increment' => (int) $this->min_increment,
            'minimum_next_bid' => $this->minimumNextBid(),
            'current_bid' => $this->current_bid === null ? null : (int) $this->current_bid,
            'bids_count' => (int) $this->bids_count,
            'extension_count' => (int) $this->extension_count,
            'has_reserve' => $this->hasReserve(),
            'reserve_met' => $this->current_bid === null ? false : $this->reserveMet(),
            'buy_now_price' => $this->buy_now_price === null ? null : (int) $this->buy_now_price,
            'allow_buy_now' => (bool) $this->allow_buy_now,
            'can_buy_now' => $this->buyNowAvailable()
                && $viewer !== null
                && ! $isSeller,
            'is_watching' => (bool) $this->resource->getAttribute('is_watching'),
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'closed_at' => optional($this->closed_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'close_reason' => $this->close_reason,
            'is_open' => $this->isOpen(),
            'is_seller' => $isSeller,
            'is_leading' => $isLeading,
            'can_bid' => $this->isOpen()
                && $viewer !== null
                && ! $isSeller
                && ! $isLeading,
            'leading_bidder' => $this->relationLoaded('currentBid') && $leadingBid?->relationLoaded('user') && $leadingBid->user !== null
                ? [
                    'id' => $leadingBid->user->id,
                    'name' => $leadingBid->user->displayName(),
                    'username' => $leadingBid->user->username,
                ]
                : null,
            'winner' => $this->whenLoaded('winner', fn () => $this->winner === null ? null : [
                'id' => $this->winner->id,
                'name' => $this->winner->displayName(),
                'username' => $this->winner->username,
            ]),
            'my_bid' => $myBid instanceof PointBidAuctionBid
                ? (new PointBidAuctionBidResource($myBid))->resolve($request)
                : null,
            'transaction_id' => $this->whenLoaded('transaction', fn () => $this->transaction?->id),
            'listing' => $this->whenLoaded('listing', fn () => $this->listing === null ? null : [
                'id' => $this->listing->id,
                'title' => $this->listing->title,
                'sale_mode' => $this->listing->sale_mode,
                'status' => $this->listing->status,
                'currency' => $this->listing->currency,
            ]),
            'seller' => $this->whenLoaded('seller', fn () => $this->seller === null ? null : [
                'id' => $this->seller->id,
                'name' => $this->seller->displayName(),
                'username' => $this->seller->username,
            ]),
            'bids' => $this->whenLoaded('bids', fn () => $this->bids
                ->map(fn (PointBidAuctionBid $bid) => (new PointBidAuctionBidResource($bid))->resolve($request))
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
