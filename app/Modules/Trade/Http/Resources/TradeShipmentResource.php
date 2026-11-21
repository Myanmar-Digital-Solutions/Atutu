<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeShipment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeShipment
 */
class TradeShipmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'carrier' => $this->carrier,
            'mode' => $this->mode,
            'tracking_number' => $this->tracking_number,
            'booking_no' => $this->booking_no,
            'container_no' => $this->container_no,
            'port_of_loading' => $this->port_of_loading,
            'port_of_discharge' => $this->port_of_discharge,
            'etd' => optional($this->etd)->toIso8601String(),
            'eta' => optional($this->eta)->toIso8601String(),
            'actual_departure_at' => optional($this->actual_departure_at)->toIso8601String(),
            'actual_arrival_at' => optional($this->actual_arrival_at)->toIso8601String(),
            'status' => $this->status,
            'exception_note' => $this->exception_note,
            'created_by' => $this->created_by,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
