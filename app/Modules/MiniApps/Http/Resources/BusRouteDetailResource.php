<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\BusRoute;
use Illuminate\Http\Request;

/**
 * @mixin BusRoute
 */
class BusRouteDetailResource extends BusRouteResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'stops' => $this->stopList(),
            'stop_details' => $this->stopDetails(),
            'notes' => $this->notes,
        ]);
    }
}
