<?php

namespace App\Modules\BusinessAccounts\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessAddon extends Model
{
    public const EFFECT_VERIFIED_BADGE = 'verified_badge';

    public const EFFECT_ANALYTICS = 'analytics';

    public const EFFECT_MAX_PRODUCTS = 'max_products';

    public const EFFECT_BROADCAST_MONTHLY_LIMIT = 'broadcast_monthly_limit';

    public const EFFECT_CHANNEL_SLOTS = 'channel_slots';

    public const EFFECTS = [
        self::EFFECT_VERIFIED_BADGE,
        self::EFFECT_ANALYTICS,
        self::EFFECT_MAX_PRODUCTS,
        self::EFFECT_BROADCAST_MONTHLY_LIMIT,
        self::EFFECT_CHANNEL_SLOTS,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'currency',
        'duration_days',
        'effect_key',
        'effect_value',
        'perks',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'duration_days' => 'integer',
            'effect_value' => 'integer',
            'perks' => 'array',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(BusinessAddonPurchase::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('price');
    }
}
