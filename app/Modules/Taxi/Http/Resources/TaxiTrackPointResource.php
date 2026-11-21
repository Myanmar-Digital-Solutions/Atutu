<?php

namespace App\Modules\Taxi\Http\Resources;

use App\Modules\Taxi\Models\TaxiRideTrackPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TaxiRideTrackPoint */
class TaxiTrackPointResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sequence' => $this->sequence,
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'heading' => $this->heading,
            'speed_kph' => $this->speed_kph,
            'accuracy' => $this->accuracy,
            'segment_km' => (float) $this->segment_km,
            'cumulative_km' => (float) $this->cumulative_km,
            'recorded_at' => optional($this->recorded_at)->toIso8601String(),
        ];
    }
}
