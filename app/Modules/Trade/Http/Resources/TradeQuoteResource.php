<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeQuote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeQuote
 */
class TradeQuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rfq_id' => $this->rfq_id,
            'supplier_org_id' => $this->supplier_org_id,
            'created_by' => $this->created_by,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'incoterm' => $this->incoterm,
            'subtotal' => (int) $this->subtotal,
            'shipping_cost' => (int) $this->shipping_cost,
            'total_amount' => (int) $this->total_amount,
            'lead_time_days' => $this->lead_time_days,
            'valid_until' => optional($this->valid_until)->toIso8601String(),
            'payment_terms' => $this->payment_terms,
            'sample_available' => (bool) $this->sample_available,
            'notes' => $this->notes,
            'status' => $this->status,
            'is_expired' => $this->isExpired(),
            'can_be_accepted' => $this->canBeAccepted(),
            'supersedes_quote_id' => $this->supersedes_quote_id,
            'conversation_id' => $this->conversation_id,
            'sent_at' => optional($this->sent_at)->toIso8601String(),
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'rejected_at' => optional($this->rejected_at)->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'supplier' => $this->whenLoaded('supplierOrg', fn () => $this->supplierOrg === null
                ? null
                : (new TradeSupplierResource($this->supplierOrg))->resolve($request)),
            'order' => $this->whenLoaded('order', fn () => $this->order === null
                ? null
                : (new TradeOrderResource($this->order))->resolve($request)),
            'rfq' => $this->whenLoaded('rfq', fn () => $this->rfq === null ? null : [
                'id' => $this->rfq->id,
                'title' => $this->rfq->title,
                'status' => $this->rfq->status,
                'currency' => $this->rfq->currency,
                'currency_exponent' => (int) $this->rfq->currency_exponent,
                'buyer_org_id' => $this->rfq->buyer_org_id,
                'deadline_at' => optional($this->rfq->deadline_at)->toIso8601String(),
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'rfq_item_id' => $item->rfq_item_id,
                'line_no' => (int) $item->line_no,
                'name' => $item->name,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'unit_price' => (int) $item->unit_price,
                'line_total' => (int) $item->line_total,
                'specs' => $item->specs,
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
