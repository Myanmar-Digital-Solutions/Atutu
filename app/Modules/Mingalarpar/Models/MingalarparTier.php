<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MingalarparTier extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'name',
        'rank',
        'color',
        'discount_percent',
        'max_discount',
        'min_spend',
        'monthly_usage_limit',
        'yearly_price',
        'currency',
        'perks',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rank' => 'integer',
            'discount_percent' => 'integer',
            'max_discount' => 'integer',
            'min_spend' => 'integer',
            'monthly_usage_limit' => 'integer',
            'yearly_price' => 'integer',
            'perks' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function offers(): HasMany
    {
        return $this->hasMany(MingalarparOffer::class, 'tier_id');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(MingalarparCard::class, 'tier_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('rank')->orderBy('id');
    }

    public function hasUnlimitedMonthlyUsage(): bool
    {
        return $this->monthly_usage_limit === null;
    }
}
