<?php

namespace App\Modules\Memberships\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MembershipPlan extends Model
{
    public const CYCLE_MONTHLY = 'monthly';

    public const CYCLE_YEARLY = 'yearly';

    public const MONTHS_PER_YEAR = 12;

    public const DAYS_PER_YEAR = 365;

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
        'trial_days',
        'discount_percent',
        'min_spend_for_discount',
        'max_discount_amount',
        'yearly_discount_percent',
        'tier_level',
        'free_shipping',
        'points_multiplier',
        'perks',
        'position',
        'is_active',
        'is_featured',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'duration_days' => 'integer',
            'trial_days' => 'integer',
            'discount_percent' => 'integer',
            'min_spend_for_discount' => 'integer',
            'max_discount_amount' => 'integer',
            'yearly_discount_percent' => 'integer',
            'tier_level' => 'integer',
            'free_shipping' => 'boolean',
            'points_multiplier' => 'float',
            'perks' => 'array',
            'position' => 'integer',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(MembershipSubscription::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('price');
    }

    /**
     * @return list<string>
     */
    public static function billingCycles(): array
    {
        return [self::CYCLE_MONTHLY, self::CYCLE_YEARLY];
    }

    public static function isValidCycle(string $cycle): bool
    {
        return in_array($cycle, self::billingCycles(), true);
    }

    public function monthlyPrice(): int
    {
        return max(0, (int) $this->price);
    }

    public function trialDays(): int
    {
        return max(0, (int) $this->trial_days);
    }

    public function hasTrial(): bool
    {
        return $this->trialDays() > 0;
    }

    public function minSpendForDiscount(): int
    {
        return max(0, (int) $this->min_spend_for_discount);
    }

    public function maxDiscountAmount(): ?int
    {
        return $this->max_discount_amount === null ? null : max(0, (int) $this->max_discount_amount);
    }

    public function tierLevel(): int
    {
        return max(0, (int) $this->tier_level);
    }

    public function isFeatured(): bool
    {
        return (bool) $this->is_featured;
    }

    /**
     * Member checkout discount for a cart subtotal, honouring the plan's
     * minimum spend and per-order cap.
     */
    public function discountAmountFor(int $subtotal): int
    {
        $percent = max(0, min(100, (int) $this->discount_percent));

        if ($subtotal <= 0 || $percent <= 0 || $subtotal < $this->minSpendForDiscount()) {
            return 0;
        }

        $amount = intdiv($subtotal * $percent, 100);
        $cap = $this->maxDiscountAmount();

        return $cap === null ? $amount : min($amount, $cap);
    }

    public function yearlyDiscountPercent(): int
    {
        return max(0, min(100, (int) $this->yearly_discount_percent));
    }

    public function yearlyBasePrice(): int
    {
        return $this->monthlyPrice() * self::MONTHS_PER_YEAR;
    }

    public function yearlyPrice(): int
    {
        return intdiv($this->yearlyBasePrice() * (100 - $this->yearlyDiscountPercent()), 100);
    }

    public function yearlySavings(): int
    {
        return max(0, $this->yearlyBasePrice() - $this->yearlyPrice());
    }

    public function yearlyEffectiveMonthlyPrice(): int
    {
        return intdiv($this->yearlyPrice(), self::MONTHS_PER_YEAR);
    }

    public function yearlyFreeMonths(): int
    {
        return (int) round($this->yearlyDiscountPercent() * self::MONTHS_PER_YEAR / 100);
    }

    public function priceForCycle(string $cycle): int
    {
        return $cycle === self::CYCLE_YEARLY ? $this->yearlyPrice() : $this->monthlyPrice();
    }

    public function durationForCycle(string $cycle): int
    {
        return $cycle === self::CYCLE_YEARLY
            ? self::DAYS_PER_YEAR
            : max(1, (int) $this->duration_days);
    }
}
