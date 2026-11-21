<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Support\TradeImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeListing
 */
class TradeListingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $storage = app(TradeImageStorage::class);

        $images = $this->whenLoaded('images', fn () => $this->images
            ->map(fn ($image) => [
                'id' => $image->id,
                'url' => $storage->url($image->path),
                'position' => (int) $image->position,
            ])
            ->values()
            ->all());

        $cover = $this->relationLoaded('images') && $this->images->isNotEmpty()
            ? $storage->url($this->images->first()->path)
            : null;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'trade_type' => $this->trade_type,
            'intent' => $this->intent,
            'category' => $this->category,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'price' => $this->price,
            'currency' => $this->currency,
            'min_order' => $this->min_order,
            'location' => $this->location,
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'image_url' => $this->image_url,
            'cover_image_url' => $cover,
            'images' => $images,
            'organization_id' => $this->organization_id,
            'trade_product_id' => $this->trade_product_id,
            'lead_type' => $this->lead_type,
            'converted_rfq_id' => $this->converted_rfq_id,
            'is_lead' => $this->lead_type !== null,
            'is_converted' => $this->converted_rfq_id !== null,
            'allow_rfq' => (bool) $this->allow_rfq,
            'visibility' => $this->visibility,
            'terms' => $this->terms,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'status' => $this->status,
            'is_open' => $this->isOpen(),
            'is_featured' => (bool) $this->is_featured,
            'is_mine' => $viewer !== null && $this->isOwnedBy($viewer),
            'views_count' => (int) $this->views_count,
            'inquiries_count' => (int) ($this->inquiries_count ?? 0),
            'seller' => $this->whenLoaded('seller', fn () => $this->seller === null ? null : [
                'id' => $this->seller->id,
                'name' => $this->seller->displayName(),
                'username' => $this->seller->username,
                'avatar_url' => $this->seller->avatar_url,
            ]),
            'my_inquiry' => $this->whenLoaded('inquiries', fn () => $this->inquiries->isEmpty()
                ? null
                : (new TradeInquiryResource($this->inquiries->first()))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
