<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeSampleRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeSampleRequest
 */
class TradeSampleRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'buyer_org_id' => $this->buyer_org_id,
            'supplier_org_id' => $this->supplier_org_id,
            'product_id' => $this->product_id,
            'requested_by' => $this->requested_by,
            'title' => $this->title,
            'quantity' => (int) $this->quantity,
            'unit' => $this->unit,
            'sample_price' => (int) $this->sample_price,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'status' => $this->status,
            'shipping_address' => $this->shipping_address,
            'carrier' => $this->carrier,
            'tracking_number' => $this->tracking_number,
            'notes' => $this->notes,
            'decision_note' => $this->decision_note,
            'decided_at' => optional($this->decided_at)->toIso8601String(),
            'shipped_at' => optional($this->shipped_at)->toIso8601String(),
            'delivered_at' => optional($this->delivered_at)->toIso8601String(),
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'is_open' => $this->isOpen(),
            'buyer_org' => $this->whenLoaded('buyerOrg', fn () => $this->buyerOrg === null
                ? null
                : (new TradeSupplierResource($this->buyerOrg))->resolve($request)),
            'supplier_org' => $this->whenLoaded('supplierOrg', fn () => $this->supplierOrg === null
                ? null
                : (new TradeSupplierResource($this->supplierOrg))->resolve($request)),
            'product' => $this->whenLoaded('product', fn () => $this->product === null
                ? null
                : (new TradeProductResource($this->product))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
