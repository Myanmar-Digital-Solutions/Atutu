<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One brand in the City Rewards family: City Mart, Ocean, City Care, Seasons,
 * City Books & Music, Safari, City Baby Club. The earn rate lives here so a brand
 * can pay differently from the network default without a config edit.
 */
class RewardMerchant extends Model
{
    public const KIND_SUPERMARKET = 'supermarket';

    public const KIND_HYPERMARKET = 'hypermarket';

    public const KIND_MARKETPLACE = 'marketplace';

    public const KIND_HEALTH_BEAUTY = 'health_beauty';

    public const KIND_BAKERY_CAFE = 'bakery_cafe';

    public const KIND_BOOKS_MUSIC = 'books_music';

    public const KIND_BABY_CLUB = 'baby_club';

    public const KIND_OTHER = 'other';

    /** @var list<string> */
    public const KINDS = [
        self::KIND_SUPERMARKET,
        self::KIND_HYPERMARKET,
        self::KIND_MARKETPLACE,
        self::KIND_HEALTH_BEAUTY,
        self::KIND_BAKERY_CAFE,
        self::KIND_BOOKS_MUSIC,
        self::KIND_BABY_CLUB,
        self::KIND_OTHER,
    ];

    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
        'name_my',
        'kind',
        'summary',
        'summary_my',
        'earn_amount',
        'points_per_amount',
        'discount_percent',
        'redeem_enabled',
        'is_active',
        'position',
        'logo_path',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'earn_amount' => 'integer',
            'points_per_amount' => 'integer',
            'discount_percent' => 'integer',
            'redeem_enabled' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function outlets(): HasMany
    {
        return $this->hasMany(RewardOutlet::class, 'merchant_id');
    }

    public function pointBatches(): HasMany
    {
        return $this->hasMany(RewardPointBatch::class, 'merchant_id');
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(RewardVoucher::class, 'merchant_id');
    }

    /**
     * @param  Builder<RewardMerchant>  $query
     * @return Builder<RewardMerchant>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function earnAmount(): int
    {
        return max(1, (int) ($this->earn_amount ?? config('atutu.loyalty.earn_amount', 1000)));
    }

    public function pointsPerAmount(): int
    {
        return $this->points_per_amount !== null
            ? max(0, (int) $this->points_per_amount)
            : max(0, (int) config('atutu.loyalty.points_per_amount', 1));
    }

    /**
     * @param  Builder<RewardMerchant>  $query
     * @return Builder<RewardMerchant>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }
}