<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPredictionStake;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Predictors never receive the hidden price used for settlement.
 *
 * @mixin PointBidPrediction
 */
class PointBidPredictionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $myStake = $this->resource->getAttribute('my_stake');
        $canManage = $viewer !== null
            && ($viewer->isAdmin() || (int) $this->created_by === (int) $viewer->id);

        return [
            'id' => $this->id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'type' => $this->type,
            'question' => $this->question,
            'threshold' => $this->threshold === null ? null : (int) $this->threshold,
            'status' => $this->status,
            'closes_at' => optional($this->closes_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'winning_option_id' => $this->winning_option_id === null ? null : (int) $this->winning_option_id,
            'pool_points' => (int) $this->pool_points,
            'fee_bps' => (int) $this->fee_bps,
            'stake_count' => (int) ($this->stakes_count ?? $this->stakes()->count()),
            'can_stake' => $this->isOpen() && $viewer !== null,
            'can_manage' => $canManage,
            'options' => $this->whenLoaded('options', fn () => $this->options
                ->map(fn ($option) => (new PointBidPredictionOptionResource($option))->resolve($request))
                ->values()
                ->all()),
            'my_stake' => $myStake instanceof PointBidPredictionStake
                ? (new PointBidPredictionStakeResource($myStake))->resolve($request)
                : null,
            'listing' => $this->whenLoaded('listing', fn () => $this->listing === null ? null : [
                'id' => $this->listing->id,
                'title' => $this->listing->title,
                'sale_mode' => $this->listing->sale_mode,
                'status' => $this->listing->status,
                'currency' => $this->listing->currency,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
