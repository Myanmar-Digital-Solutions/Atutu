<?php

namespace App\Modules\Shop\Models\Concerns;

use App\Modules\Shop\Models\Product;

trait MatchesProductScope
{
    public function matchesProduct(Product $product): bool
    {
        return match ($this->applies_to) {
            'category' => $this->shop_category_id !== null
                && (int) $product->shop_category_id === (int) $this->shop_category_id,
            'product' => $this->product_id !== null
                && (int) $product->id === (int) $this->product_id,
            'vendor' => $this->vendor_id !== null
                && (int) $product->vendor_id === (int) $this->vendor_id,
            default => true,
        };
    }

    public function scopeLabel(): string
    {
        return match ($this->applies_to) {
            'category' => 'Category',
            'product' => 'Product',
            'vendor' => 'Seller',
            default => 'Entire shop',
        };
    }
}
