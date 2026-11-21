<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeInquiry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeInquiry
 */
class TradeInquiryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trade_listing_id' => $this->trade_listing_id,
            'message' => $this->message,
            'quantity' => $this->quantity,
            'offered_price' => $this->offered_price,
            'status' => $this->status,
            'buyer' => $this->whenLoaded('buyer', fn () => $this->buyer === null ? null : [
                'id' => $this->buyer->id,
                'name' => $this->buyer->displayName(),
                'username' => $this->buyer->username,
                'avatar_url' => $this->buyer->avatar_url,
            ]),
            'listing' => $this->whenLoaded('listing', fn () => $this->listing === null ? null : [
                'id' => $this->listing->id,
                'title' => $this->listing->title,
                'slug' => $this->listing->slug,
                'trade_type' => $this->listing->trade_type,
                'intent' => $this->listing->intent,
                'category' => $this->listing->category,
                'price' => $this->listing->price,
                'currency' => $this->listing->currency,
                'unit' => $this->listing->unit,
                'image_url' => $this->listing->image_url,
                'status' => $this->listing->status,
                'seller_id' => $this->listing->user_id,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
