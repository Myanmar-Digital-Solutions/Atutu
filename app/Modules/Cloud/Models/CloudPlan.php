<?php

namespace App\Modules\Cloud\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named bundle of gigabytes sold for less than buying them one at a time.
 *
 * The locker sells per-gigabyte rent by default, which needs no catalogue at all; a
 * plan row exists so an operator can put a friendlier price on 5 GB or 20 GB and have
 * it show up on the buy screen. Nothing is seeded with invented discounts — a
 * deployment decides its own tiers, and until it does the catalogue is simply empty.
 */
class CloudPlan extends Model
{
    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_YEARLY = 'yearly';

    /**
     * @var list<string>
     */
    public const CYCLES = [self::CYCLE_MONTHLY, self::CYCLE_YEARLY];

    protected $table = 'cloud_plans';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'description',
        'gigabytes',
        'price_monthly',
        'price_yearly',
        'currency',
        'badge',
        'position',
        'is_active',
        'is_public',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gigabytes' => 'integer',
            'price_monthly' => 'integer',
            'price_yearly' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    public static function isValidCycle(string $cycle): bool
    {
        return in_array($cycle, self::CYCLES, true);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CloudSubscription::class, 'cloud_plan_id');
    }

    public function scopeOnSale(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_public', true);
    }

    /**
     * A plan that sells no yearly price is a monthly-only product, so a yearly cycle
     * is refused rather than silently charged at the monthly rate for twelve months.
     */
    public function offersCycle(string $cycle): bool
    {
        return $cycle === self::CYCLE_MONTHLY || (int) $this->price_yearly > 0;
    }

    public function priceForCycle(string $cycle): int
    {
        return max(0, (int) ($cycle === self::CYCLE_YEARLY
            ? ($this->price_yearly ?? $this->yearlyBasePrice())
            : $this->price_monthly));
    }

    public function yearlyBasePrice(): int
    {
        return max(0, (int) $this->price_monthly) * 12;
    }

    public function durationForCycle(string $cycle): int
    {
        $billing = (array) config('atutu.cloud.billing', []);

        return $cycle === self::CYCLE_YEARLY
            ? max(1, (int) ($billing['yearly_period_days'] ?? 365))
            : max(1, (int) ($billing['period_days'] ?? 30));
    }
}
