<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeRfq;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeRfq
 */
class TradeRfqResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'buyer_org_id' => $this->buyer_org_id,
            'buyer_user_id' => $this->buyer_user_id,
            'trade_category_id' => $this->trade_category_id,
            'title' => $this->title,
            'description' => $this->description,
            'category' => $this->category,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'destination_country' => $this->destination_country,
            'destination_city' => $this->destination_city,
            'incoterm' => $this->incoterm,
            'required_certifications' => $this->required_certifications,
            'sample_required' => (bool) $this->sample_required,
            'required_lead_days' => $this->required_lead_days,
            'visibility' => $this->visibility,
            'deadline_at' => optional($this->deadline_at)->toIso8601String(),
            'status' => $this->status,
            'is_open' => $this->isAcceptingQuotes(),
            'can_accept_quotes' => $this->isAcceptingQuotes(),
            'awarded_quote_id' => $this->awarded_quote_id,
            'conversation_id' => $this->conversation_id,
            'source_listing_id' => $this->source_listing_id,
            'closed_at' => optional($this->closed_at)->toIso8601String(),
            'close_reason' => $this->close_reason,
            'buyer_org' => $this->whenLoaded('buyerOrg', fn () => $this->buyerOrg === null
                ? null
                : (new TradeSupplierResource($this->buyerOrg))->resolve($request)),
            'buyer' => $this->whenLoaded('buyer', fn () => $this->buyer === null ? null : [
                'id' => $this->buyer->id,
                'name' => $this->buyer->displayName(),
                'username' => $this->buyer->username,
                'avatar_url' => $this->buyer->avatar_url,
            ]),
            'category_ref' => $this->whenLoaded('categoryRef', fn () => $this->categoryRef === null
                ? null
                : (new TradeCategoryResource($this->categoryRef))->resolve($request)),
            'source_listing' => $this->whenLoaded('sourceListing', fn () => $this->sourceListing === null
                ? null
                : (new TradeListingResource($this->sourceListing))->resolve($request)),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'line_no' => (int) $item->line_no,
                'name' => $item->name,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'target_unit_price' => $item->target_unit_price,
                'specs' => $item->specs,
            ])->values()->all()),
            'awarded_quote' => $this->whenLoaded('awardedQuote', fn () => $this->awardedQuote === null
                ? null
                : (new TradeQuoteResource($this->awardedQuote))->resolve($request)),
            'quotes_count' => $this->whenCounted('quotes'),
            'invites_count' => $this->whenCounted('invites'),
            'invited' => (bool) ($this->viewer_invited ?? false),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
