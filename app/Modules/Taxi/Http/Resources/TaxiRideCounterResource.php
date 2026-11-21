<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiRideCounter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiRideCounter */
class TaxiRideCounterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ride_id' => $this->ride_id,
            'driver_id' => $this->driver_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'responded_at' => optional($this->responded_at)->toIso8601String(),
            'driver' => $this->whenLoaded(
                'driver',
                fn () => $this->driver === null ? null : new TaxiDriverResource($this->driver),
            ),
        ];
    }
}
