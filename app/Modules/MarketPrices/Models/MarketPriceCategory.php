<?php

namespace App\Modules\MarketPrices\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketPriceCategory extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'icon',
        'color',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(MarketPriceItem::class, 'category_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
