<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariant extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'name',
        'options',
        'sku',
        'price',
        'sale_price',
        'sale_ends_at',
        'stock_quantity',
        'image_url',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'price' => 'integer',
            'sale_price' => 'integer',
            'sale_ends_at' => 'datetime',
            'stock_quantity' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isOnSale(): bool
    {
        if ($this->sale_price === null || (int) $this->sale_price >= $this->basePrice()) {
            return false;
        }

        return $this->sale_ends_at === null || $this->sale_ends_at->isFuture();
    }

    public function basePrice(): int
    {
        return (int) ($this->price ?? $this->product?->price ?? 0);
    }

    public function effectivePrice(): int
    {
        return $this->isOnSale() ? (int) $this->sale_price : $this->basePrice();
    }

    public function inStock(): bool
    {
        return $this->stock_quantity > 0;
    }

    public function label(): string
    {
        return $this->name;
    }
}
