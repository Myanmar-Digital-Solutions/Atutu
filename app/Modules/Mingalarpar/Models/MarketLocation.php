<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MarketLocation extends Model
{
    protected $table = 'mingalarpar_market_locations';

    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'merchant_id',
        'name',
        'address',
        'city',
        'township',
        'latitude',
        'longitude',
        'phone',
        'is_primary',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'merchant_id' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_primary' => 'boolean',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(MarketMerchant::class, 'merchant_id');
    }

    public function hours(): HasMany
    {
        return $this->hasMany(MarketHour::class, 'location_id')->orderBy('day_of_week');
    }

    public function offerLinks(): HasMany
    {
        return $this->hasMany(MarketOfferLocation::class, 'location_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
