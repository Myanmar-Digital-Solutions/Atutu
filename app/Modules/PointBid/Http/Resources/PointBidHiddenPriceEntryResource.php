<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidHiddenPriceEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only exposed to the seller, buyer and administrators.
 *
 * @mixin PointBidHiddenPriceEntry
 */
class PointBidHiddenPriceEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'price' => $this->price,
            'currency' => $this->currency,
            'recorded_by' => $this->recorded_by,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
