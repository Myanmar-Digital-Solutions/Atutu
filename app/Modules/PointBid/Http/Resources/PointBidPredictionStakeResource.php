<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidPredictionStake;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PointBidPredictionStake
 */
class PointBidPredictionStakeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pointbid_prediction_id' => $this->pointbid_prediction_id,
            'pointbid_prediction_option_id' => $this->pointbid_prediction_option_id,
            'points' => (int) $this->points,
            'weight_bps' => (int) $this->weight_bps,
            'effective_points' => (int) $this->effective_points,
            'status' => $this->status,
            'payout_points' => (int) $this->payout_points,
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'option' => $this->whenLoaded('option', fn () => $this->option === null ? null : [
                'id' => $this->option->id,
                'label' => $this->option->label,
                'is_winning' => (bool) $this->option->is_winning,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
