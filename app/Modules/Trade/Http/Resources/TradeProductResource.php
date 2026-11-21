<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeProduct
 */
class TradeProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'shop_product_id' => $this->shop_product_id,
            'item_id' => $this->item_id,
            'trade_category_id' => $this->trade_category_id,
            'title' => $this->title,
            'slug' => $this->slug,
            'category' => $this->category,
            'description' => $this->description,
            'unit' => $this->unit,
            'moq' => $this->moq,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'price_min' => $this->price_min,
            'price_max' => $this->price_max,
            'lead_time_days' => $this->lead_time_days,
            'incoterms' => $this->incoterms,
            'hs_code' => $this->hs_code,
            'origin_country' => $this->origin_country,
            'port_of_loading' => $this->port_of_loading,
            'packaging' => $this->packaging,
            'attributes' => $this->attributes,
            'images' => $this->images,
            'certifications' => $this->certifications,
            'sample_available' => (bool) $this->sample_available,
            'sample_price' => $this->sample_price,
            'channel' => $this->channel,
            'status' => $this->status,
            'is_featured' => (bool) $this->is_featured,
            'views_count' => (int) $this->views_count,
            'category_ref' => $this->whenLoaded('categoryRef', fn () => $this->categoryRef === null
                ? null
                : (new TradeCategoryResource($this->categoryRef))->resolve($request)),
            'supplier' => $this->whenLoaded('organization', fn () => $this->organization === null
                ? null
                : (new TradeSupplierResource($this->organization))->resolve($request)),
            'tiers' => $this->whenLoaded('tiers', fn () => $this->tiers->map(fn ($tier) => [
                'id' => $tier->id,
                'min_qty' => (int) $tier->min_qty,
                'max_qty' => $tier->max_qty === null ? null : (int) $tier->max_qty,
                'unit_price' => (int) $tier->unit_price,
                'currency' => $tier->currency,
                'currency_exponent' => (int) $tier->currency_exponent,
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
