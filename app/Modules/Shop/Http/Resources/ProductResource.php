<?php

namespace App\Modules\Shop\Http\Resources;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductVariant;
use App\Modules\Shop\Support\DigitalProductStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $variantsLoaded = $this->relationLoaded('variants');
        $activeVariants = $variantsLoaded
            ? $this->variants->where('is_active', true)->values()
            : collect();

        $requiresVariant = ! $this->isDigital() && $activeVariants->isNotEmpty();

        $effectivePrice = $requiresVariant
            ? $this->displayPriceFrom($activeVariants)
            : $this->effectivePrice();

        $onSale = $requiresVariant
            ? $activeVariants->contains(fn (ProductVariant $variant): bool => $variant->isOnSale())
            : $this->isOnSale();

        $defaultVariant = $activeVariants->first(fn (ProductVariant $variant): bool => $variant->inStock())
            ?? $activeVariants->first();

        $isEbook = $this->isEbook();
        $publisher = $isEbook
            ? ($this->relationLoaded('publisher') ? $this->publisher : $this->publisher()->first())
            : null;
        $credits = $isEbook
            ? ($this->relationLoaded('royaltySplits')
                ? $this->royaltySplits
                : $this->royaltySplits()->with(['user:id,name', 'publisher:id,name'])->get())
            : collect();

        $optionGroupsLoaded = $this->relationLoaded('optionGroups');
        $optionGroups = $optionGroupsLoaded
            ? $this->optionGroups
                ->map(fn ($group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'description' => $group->description,
                    'min_select' => $group->minimumSelections(),
                    'max_select' => $group->maximumSelections(),
                    'is_required' => (bool) $group->is_required,
                    'position' => (int) $group->position,
                    'options' => $group->options
                        ->where('is_active', true)
                        ->sortBy([['position', 'asc'], ['id', 'asc']])
                        ->map(fn ($option): array => [
                            'id' => $option->id,
                            'name' => $option->name,
                            'price_delta' => (int) $option->price_delta,
                            'is_default' => (bool) $option->is_default,
                            'position' => (int) $option->position,
                        ])
                        ->values()
                        ->all(),
                ])
                ->filter(fn (array $group): bool => $group['options'] !== [])
                ->values()
                ->all()
            : [];

        return [
            'id' => $this->id,
            'category_id' => $this->shop_category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category === null
                ? null
                : [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                    'slug' => $this->category->slug,
                ]),
            'vendor_id' => $this->vendor_id,
            'contributor' => $this->contributor_id === null
                ? null
                : [
                    'id' => $this->contributor_id,
                    'name' => $this->relationLoaded('contributor')
                        ? $this->contributor?->name
                        : null,
                ],
            'submission_status' => $this->submission_status,
            'review_note' => $this->submission_status === Product::SUBMISSION_REJECTED
                ? $this->review_note
                : null,
            'submitted_at' => optional($this->submitted_at)->toIso8601String(),
            'vendor' => $this->whenLoaded('vendor', fn () => $this->vendor === null
                ? null
                : [
                    'id' => $this->vendor->id,
                    'name' => $this->vendor->name,
                    'slug' => $this->vendor->slug,
                    'logo_url' => $this->vendor->logo_url,
                    'genre' => $this->vendor->artist_genre,
                    'is_verified' => (bool) $this->vendor->is_verified,
                    'is_artist' => $this->vendor->isArtist(),
                ]),
            'publisher' => $publisher === null ? null : [
                'id' => $publisher->id,
                'name' => $publisher->name,
                'slug' => $publisher->slug,
                'logo_url' => $publisher->logo_url,
            ],
            'credits' => $credits
                ->map(fn ($split): array => [
                    'role' => $split->role,
                    'role_label' => $split->roleLabel(),
                    'name' => $split->displayName(),
                ])
                ->values()
                ->all(),
            'name' => $this->name,
            'slug' => $this->slug,
            'type' => $this->product_type ?? Product::TYPE_PHYSICAL,
            'author' => $isEbook ? $this->authorLine() : null,
            'pages' => $isEbook ? ($this->pages === null ? null : (int) $this->pages) : null,
            'language' => $isEbook ? $this->language : null,
            'is_free' => $this->isFree(),
            'is_digital' => $this->isDigital(),
            'digital' => $this->digitalMetadata(),
            'album_title' => $this->album_title,
            'track_number' => $this->track_number,
            'release_date' => optional($this->release_date)->toDateString(),
            'play_count' => (int) $this->play_count,
            'full_play_count' => (int) $this->full_play_count,
            'preview_url' => $this->hasPreview()
                ? app(DigitalProductStorage::class)->previewUrl($this->preview_path)
                : null,
            'description' => $this->description,
            'sku' => $this->sku,
            'price' => $this->price,
            'sale_price' => $this->sale_price,
            'effective_price' => $effectivePrice,
            'display_price' => $effectivePrice,
            'on_sale' => $onSale,
            'sale_ends_at' => optional($this->sale_ends_at)->toIso8601String(),
            'brand' => $this->brand,
            'condition' => $this->condition ?? Product::CONDITION_NEW,
            'weight_grams' => $this->weight_grams,
            'dimensions' => [
                'width_cm' => $this->width_cm,
                'height_cm' => $this->height_cm,
                'length_cm' => $this->length_cm,
            ],
            'tags' => $this->tags ?? [],
            'warranty_info' => $this->warranty_info,
            'return_policy' => $this->return_policy,
            'currency' => $this->currency,
            'stock_quantity' => $this->isDigital() || ! $this->tracksStock()
                ? null
                : ($requiresVariant
                    ? (int) $activeVariants->sum('stock_quantity')
                    : $this->stock_quantity),
            'track_stock' => $this->tracksStock(),
            'in_stock' => $requiresVariant
                ? $activeVariants->contains(fn (ProductVariant $variant): bool => $variant->inStock())
                : $this->inStock(),
            'preparation_minutes' => $this->preparation_minutes,
            'calories' => $this->calories,
            'dietary_tags' => $this->dietary_tags ?? [],
            'requires_variant' => $requiresVariant,
            'default_variant_id' => $defaultVariant?->id,
            'option_groups' => $this->when($optionGroupsLoaded, fn () => $optionGroups),
            'has_options' => $optionGroups !== [],
            'is_bestseller' => (bool) $this->is_featured,
            'variants' => $this->when($variantsLoaded, fn () => $activeVariants
                ->map(fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'options' => $variant->options ?? [],
                    'sku' => $variant->sku,
                    'price' => $variant->basePrice(),
                    'sale_price' => $variant->sale_price,
                    'effective_price' => $variant->effectivePrice(),
                    'on_sale' => $variant->isOnSale(),
                    'stock_quantity' => $variant->stock_quantity,
                    'in_stock' => $variant->inStock(),
                    'image_url' => $variant->image_url,
                    'position' => $variant->position,
                ])
                ->values()
                ->all()),
            'images' => $this->whenLoaded('images', fn () => $this->images
                ->map(fn ($image): array => [
                    'id' => $image->id,
                    'url' => $image->url,
                    'alt' => $image->alt,
                    'position' => $image->position,
                ])
                ->values()
                ->all()),
            'image_url' => $this->image_url,
            'is_featured' => (bool) $this->is_featured,
            'rating_average' => $this->when(
                $this->reviews_avg_rating !== null,
                fn () => round((float) $this->reviews_avg_rating, 1),
            ),
            'rating_count' => $this->when(
                $this->reviews_count !== null,
                (int) $this->reviews_count,
            ),
            'is_active' => (bool) $this->is_active,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     */
    private function displayPriceFrom($variants): int
    {
        $prices = $variants
            ->map(fn (ProductVariant $variant): int => $variant->effectivePrice())
            ->filter(fn (int $price): bool => $price > 0);

        return $prices->isEmpty() ? $this->effectivePrice() : (int) $prices->min();
    }
}
