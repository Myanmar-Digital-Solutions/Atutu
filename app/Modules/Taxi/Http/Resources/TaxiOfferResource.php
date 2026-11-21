<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiRideOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiRideOffer */
class TaxiOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'distance_km' => $this->distance_km === null ? null : (float) $this->distance_km,
            'eta_minutes' => $this->eta_minutes,
            'expires_at' => $this->expires_at->toIso8601String(),
            'ride' => $this->whenLoaded(
                'ride',
                fn () => new TaxiRideResource($this->ride),
            ),
        ];
    }
}
