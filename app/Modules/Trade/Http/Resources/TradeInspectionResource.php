<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeInspection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeInspection
 */
class TradeInspectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'order_id' => $this->order_id,
            'provider_id' => $this->provider_id,
            'requested_by' => $this->requested_by,
            'scope' => $this->scope,
            'status' => $this->status,
            'result' => $this->result,
            'fee' => (int) $this->fee,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'scheduled_at' => optional($this->scheduled_at)->toIso8601String(),
            'started_at' => optional($this->started_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'report_document_id' => $this->report_document_id,
            'notes' => $this->notes,
            'is_open' => $this->isOpen(),
            'provider' => $this->whenLoaded('provider', fn () => $this->provider === null
                ? null
                : (new TradeInspectionProviderResource($this->provider))->resolve($request)),
            'order' => $this->whenLoaded('order', fn () => $this->order === null
                ? null
                : (new TradeOrderResource($this->order))->resolve($request)),
            'report_document' => $this->whenLoaded('reportDocument', fn () => $this->reportDocument === null ? null : [
                'id' => $this->reportDocument->id,
                'title' => $this->reportDocument->title,
                'type' => $this->reportDocument->type,
                'status' => $this->reportDocument->status,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
