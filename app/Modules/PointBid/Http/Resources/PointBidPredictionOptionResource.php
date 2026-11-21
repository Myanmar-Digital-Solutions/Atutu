<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidPredictionOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PointBidPredictionOption
 */
class PointBidPredictionOptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'min_value' => $this->min_value === null ? null : (int) $this->min_value,
            'max_value' => $this->max_value === null ? null : (int) $this->max_value,
            'outcome' => $this->outcome,
            'position' => (int) $this->position,
            'is_winning' => (bool) $this->is_winning,
        ];
    }
}
