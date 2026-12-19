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
        'price_currency',
        'has_sell_price',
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
            'has_sell_price' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        /*
         * The column is NOT NULL so no card can be read back without knowing what it is
         * priced in, which puts the fallback on the write rather than the read: a row
         * saved without a currency is quoted in whatever the platform sells in today,
         * which is what lets the panel treat the box as an ordinary optional field.
         */
        static::saving(function (self $item): void {
            $item->price_currency = strtoupper(
                (string) ($item->price_currency ?: config('market_prices.currency', 'MMK'))
            );
        });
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

    public function watchers(): HasMany
    {
        return $this->hasMany(MarketPriceWatch::class, 'item_id');
    }

    /**
     * The currency this item's price is expressed in. Almost everything is kyat;
     * a raw world gold quote is dollars, and labelling it kyat would be a lie.
     */
    public function priceCurrency(): string
    {
        return (string) ($this->price_currency ?: config('market_prices.currency', 'MMK'));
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
