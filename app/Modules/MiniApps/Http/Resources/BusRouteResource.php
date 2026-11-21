<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\BusRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusRoute
 */
class BusRouteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $stops = $this->stopList();

        return [
            'id' => $this->id,
            'line_number' => $this->line_number,
            'origin' => $this->origin,
            'destination' => $this->destination,
            'fare' => $this->fare,
            'service_start' => $this->service_start,
            'service_end' => $this->service_end,
            'stop_count' => count($stops),
            'has_details' => $this->fare !== null
                || $stops !== []
                || $this->stopDetails() !== []
                || ($this->notes !== null && trim((string) $this->notes) !== ''),
            'position' => $this->position,
        ];
    }
}
