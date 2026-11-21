<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeTenderLot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeTenderLot
 */
class TradeTenderLotResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tender_id' => $this->tender_id,
            'lot_no' => (int) $this->lot_no,
            'title' => $this->title,
            'description' => $this->description,
            'quantity' => (int) $this->quantity,
            'unit' => $this->unit,
            'budget' => $this->budget === null ? null : (int) $this->budget,
            'specs' => $this->specs,
            'delivery_at' => optional($this->delivery_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
