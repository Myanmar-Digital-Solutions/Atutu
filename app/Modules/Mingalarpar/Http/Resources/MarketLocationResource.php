<?php

namespace App\Modules\Mingalarpar\Http\Resources;

use App\Modules\Mingalarpar\Models\MarketHour;
use App\Modules\Mingalarpar\Models\MarketLocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MarketLocation
 */
class MarketLocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'address' => $this->address,
            'city' => $this->city,
            'township' => $this->township,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'phone' => $this->phone,
            'is_primary' => $this->is_primary,
            'status' => $this->status,
            'distance_km' => $this->distance_km ?? null,
            'hours' => $this->whenLoaded(
                'hours',
                fn () => $this->hours
                    ->map(fn (MarketHour $hour) => [
                        'day_of_week' => $hour->day_of_week,
                        'opens_at' => $hour->opens_at,
                        'closes_at' => $hour->closes_at,
                        'is_closed' => $hour->is_closed,
                    ])
                    ->values()
                    ->all(),
            ),
        ];
    }
}
