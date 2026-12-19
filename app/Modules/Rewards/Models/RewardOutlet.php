<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A participating store a member can present their card or app at.
 */
class RewardOutlet extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'merchant_id',
        'name',
        'name_my',
        'city',
        'address',
        'phone',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'merchant_id' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(RewardMerchant::class, 'merchant_id');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(RewardVoucher::class, 'outlet_id');
    }

    /**
     * @param  Builder<RewardOutlet>  $query
     * @return Builder<RewardOutlet>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<RewardOutlet>  $query
     * @return Builder<RewardOutlet>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }
}