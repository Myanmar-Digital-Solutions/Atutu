<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeDispute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeDispute
 */
class TradeDisputeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'opened_by_user_id' => $this->opened_by_user_id,
            'opened_by_org_id' => $this->opened_by_org_id,
            'against_org_id' => $this->against_org_id,
            'reason_code' => $this->reason_code,
            'description' => $this->description,
            'claimed_amount' => $this->claimed_amount === null ? null : (int) $this->claimed_amount,
            'status' => $this->status,
            'resolution' => $this->resolution,
            'resolution_note' => $this->resolution_note,
            'resolved_by' => $this->resolved_by,
            'resolved_at' => optional($this->resolved_at)->toIso8601String(),
            'escrow_frozen_at' => optional($this->escrow_frozen_at)->toIso8601String(),
            'sla_due_at' => optional($this->sla_due_at)->toIso8601String(),
            'is_open' => $this->isOpen(),
            'order' => $this->whenLoaded('order', fn () => $this->order === null ? null : [
                'id' => $this->order->id,
                'number' => $this->order->number,
                'status' => $this->order->status,
                'total' => (int) $this->order->total,
                'currency' => $this->order->currency,
            ]),
            'evidence' => $this->whenLoaded('evidence', fn () => $this->evidence->map(fn ($evidence) => [
                'id' => $evidence->id,
                'uploaded_by' => $evidence->uploaded_by,
                'type' => $evidence->type,
                'body' => $evidence->body,
                'file_path' => $evidence->file_path,
                'created_at' => optional($evidence->created_at)->toIso8601String(),
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
