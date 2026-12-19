<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The City Gift catalogue. A gift is priced in kyat, in points, or in both, and
 * buying one issues a voucher or an airtime top-up rather than shipping anything.
 */
class RewardGift extends Model
{
    public const KIND_GIFT_CARD = 'gift_card';

    public const KIND_DONATION = 'donation';

    public const KIND_VOUCHER = 'voucher';

    public const KIND_AIRTIME = 'airtime';

    /** @var list<string> */
    public const KINDS = [
        self::KIND_GIFT_CARD,
        self::KIND_DONATION,
        self::KIND_VOUCHER,
        self::KIND_AIRTIME,
    ];

    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
        'name_my',
        'kind',
        'description',
        'description_my',
        'price_amount',
        'price_points',
        'min_amount',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_amount' => 'integer',
            'price_points' => 'integer',
            'min_amount' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    /**
     * @param  Builder<RewardGift>  $query
     * @return Builder<RewardGift>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<RewardGift>  $query
     * @return Builder<RewardGift>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }
}