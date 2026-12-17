<?php

namespace App\Modules\MarketPrices\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Shop\Models\Product;
use App\Modules\Trade\Models\TradeProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketPriceItem extends Model
{
    use KeepsPlatformConnection;

    protected $fillable = [
        'category_id',
        'slug',
        'name',
        'name_myanmar',
        'unit',
        'unit_myanmar',
        'description',
        'keywords',
        'image_url',
        'barcode',
        'is_featured',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MarketPriceCategory::class, 'category_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(MarketPriceQuote::class, 'item_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(MarketPriceAlert::class, 'item_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'item_id');
    }

    public function tradeProducts(): HasMany
    {
        return $this->hasMany(TradeProduct::class, 'item_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        return $query->where(function (Builder $query) use ($like): void {
            $query->where('name', 'like', $like)
                ->orWhere('name_myanmar', 'like', $like)
                ->orWhere('keywords', 'like', $like)
                ->orWhere('slug', 'like', $like);
        });
    }
}
