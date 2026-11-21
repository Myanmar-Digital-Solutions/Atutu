<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidPrivateOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PointBidPrivateOffer
 */
class PointBidPrivateOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'message' => $this->message,
            'status' => $this->status,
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
            'selected_at' => optional($this->selected_at)->toIso8601String(),
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
