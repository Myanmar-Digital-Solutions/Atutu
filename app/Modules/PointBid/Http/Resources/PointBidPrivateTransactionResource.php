<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Support\PointBidAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hidden prices are only serialised for the seller, buyer and administrators.
 *
 * @mixin PointBidPrivateTransaction
 */
class PointBidPrivateTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $canViewPrice = PointBidAccess::canViewHiddenPrice($viewer, $this->resource);
        $isAdmin = $viewer !== null && $viewer->isAdmin();
        $awaiting = $this->isAwaitingConfirmation();
        $myColumn = $viewer !== null && $viewer->id === $this->seller_id
            ? 'seller_confirmed_at'
            : 'buyer_confirmed_at';

        return [
            'id' => $this->id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'pointbid_auction_id' => $this->pointbid_auction_id === null ? null : (int) $this->pointbid_auction_id,
            'status' => $this->status,
            'currency' => $this->currency,
            'final_price' => $canViewPrice ? $this->final_price : null,
            'commission_bps' => $canViewPrice ? (int) $this->commission_bps : null,
            'commission_amount' => $isAdmin ? $this->commission_amount : null,
            'seller_confirmed' => $this->seller_confirmed_at !== null,
            'buyer_confirmed' => $this->buyer_confirmed_at !== null,
            'can_confirm' => $awaiting
                && $viewer !== null
                && $this->isParticipant($viewer)
                && $this->{$myColumn} === null
                && ! $this->deadlinePassed(),
            'confirmation_deadline' => optional($this->confirmation_deadline)->toIso8601String(),
            'confirmed_at' => optional($this->confirmed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'seller' => $this->whenLoaded('seller', fn () => $this->seller === null ? null : [
                'id' => $this->seller->id,
                'name' => $this->seller->displayName(),
                'username' => $this->seller->username,
            ]),
            'buyer' => $this->whenLoaded('buyer', fn () => $this->buyer === null ? null : [
                'id' => $this->buyer->id,
                'name' => $this->buyer->displayName(),
                'username' => $this->buyer->username,
            ]),
            'listing' => $this->whenLoaded('listing', fn () => $this->listing === null ? null : [
                'id' => $this->listing->id,
                'title' => $this->listing->title,
                'status' => $this->listing->status,
                'sale_mode' => $this->listing->sale_mode,
                'currency' => $this->listing->currency,
            ]),
            'ledger' => $canViewPrice && $this->relationLoaded('ledgerEntries')
                ? $this->ledgerEntries
                    ->map(fn ($entry) => (new PointBidHiddenPriceEntryResource($entry))->resolve($request))
                    ->values()
                    ->all()
                : null,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
