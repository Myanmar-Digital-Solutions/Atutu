<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeNegotiation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeNegotiation
 */
class TradeNegotiationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rfq_id' => $this->rfq_id,
            'quote_id' => $this->quote_id,
            'buyer_org_id' => $this->buyer_org_id,
            'supplier_org_id' => $this->supplier_org_id,
            'conversation_id' => $this->conversation_id,
            'subject' => $this->subject,
            'status' => $this->status,
            'is_open' => $this->isOpen(),
            'opened_by' => $this->opened_by,
            'last_offer_id' => $this->last_offer_id,
            'accepted_offer_id' => $this->accepted_offer_id,
            'opened_at' => optional($this->opened_at)->toIso8601String(),
            'closed_at' => optional($this->closed_at)->toIso8601String(),
            'buyer_org' => $this->whenLoaded('buyerOrg', fn () => $this->buyerOrg === null
                ? null
                : (new TradeSupplierResource($this->buyerOrg))->resolve($request)),
            'supplier_org' => $this->whenLoaded('supplierOrg', fn () => $this->supplierOrg === null
                ? null
                : (new TradeSupplierResource($this->supplierOrg))->resolve($request)),
            'quote' => $this->whenLoaded('quote', fn () => $this->quote === null ? null : [
                'id' => $this->quote->id,
                'status' => $this->quote->status,
                'currency' => $this->quote->currency,
                'currency_exponent' => (int) $this->quote->currency_exponent,
                'total_amount' => (int) $this->quote->total_amount,
                'valid_until' => optional($this->quote->valid_until)->toIso8601String(),
            ]),
            'rfq' => $this->whenLoaded('rfq', fn () => $this->rfq === null ? null : [
                'id' => $this->rfq->id,
                'title' => $this->rfq->title,
                'status' => $this->rfq->status,
                'currency' => $this->rfq->currency,
                'buyer_org_id' => $this->rfq->buyer_org_id,
            ]),
            'offers' => $this->whenLoaded('offers', fn () => $this->offers->map(fn ($offer) => [
                'id' => $offer->id,
                'quote_id' => $offer->quote_id,
                'user_id' => $offer->user_id,
                'organization_id' => $offer->organization_id,
                'side' => $offer->side,
                'type' => $offer->type,
                'unit_price' => $offer->unit_price,
                'quantity' => $offer->quantity,
                'delivery_days' => $offer->delivery_days,
                'payment_terms' => $offer->payment_terms,
                'incoterm' => $offer->incoterm,
                'currency' => $offer->currency,
                'currency_exponent' => (int) $offer->currency_exponent,
                'total_amount' => $offer->total_amount,
                'notes' => $offer->notes,
                'status' => $offer->status,
                'responded_at' => optional($offer->responded_at)->toIso8601String(),
                'user' => $offer->relationLoaded('user') && $offer->user !== null ? [
                    'id' => $offer->user->id,
                    'name' => $offer->user->displayName(),
                    'avatar_url' => $offer->user->avatar_url,
                ] : null,
                'created_at' => optional($offer->created_at)->toIso8601String(),
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
