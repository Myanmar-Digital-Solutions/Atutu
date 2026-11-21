<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidAuctionBid;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PointBidAuctionBid
 */
class PointBidAuctionBidResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'pointbid_auction_id' => $this->pointbid_auction_id,
            'amount' => (int) $this->amount,
            'kind' => (string) $this->kind,
            'status' => $this->status,
            'is_mine' => $viewer !== null && (int) $viewer->id === (int) $this->user_id,
            'placed_at' => optional($this->placed_at)->toIso8601String(),
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
            ]),
        ];
    }
}
