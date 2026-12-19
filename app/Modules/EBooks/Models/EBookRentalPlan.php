<?php

namespace App\Modules\EBooks\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What borrowing costs. Two shapes, because a Myanmar reader pays both ways: per title
 * by the day for one book they want now, or a club period that bills once and opens a
 * handful of titles — Wun Zinn's "four books, charged every fortnight".
 *
 * `price` is only an override. Left at zero the cycle costs daily_rate x period_days, and a
 * club pays that rate for each title it admits, so the number a member sees is derived from
 * the same two figures the storefront advertises, which means repricing a day rate moves
 * every cycle built on it without anyone remembering to edit twice.
 */
class EBookRentalPlan extends Model
{
    public const KIND_PER_TITLE = 'per_title';

    public const KIND_CLUB = 'club';

    public const KINDS = [self::KIND_PER_TITLE, self::KIND_CLUB];

    protected $table = 'ebook_rental_plans';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_my',
        'description',
        'description_my',
        'kind',
        'daily_rate',
        'period_days',
        'title_limit',
        'price',
        'currency',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily_rate' => 'decimal:2',
            'period_days' => 'integer',
            'title_limit' => 'integer',
            'price' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('position')->orderBy('id');
    }

    public function rentals(): HasMany
    {
        return $this->hasMany(EBookRental::class, 'plan_id');
    }

    public function periodDays(): int
    {
        return max(1, (int) $this->period_days);
    }

    public function titleLimit(): int
    {
        return max(1, (int) $this->title_limit);
    }

    public function isClub(): bool
    {
        return $this->kind === self::KIND_CLUB;
    }

    /**
     * What one cycle costs when the member is charged for the whole period up front. The
     * published rate is per book per day, so a club cycle carries its title count; the
     * override exists because a store that means "525 for four books" should not need a
     * code change to say so.
     */
    public function cyclePrice(): int
    {
        $override = (int) $this->price;

        if ($override > 0) {
            return $override;
        }

        return (int) round((float) $this->daily_rate * $this->periodDays() * ($this->isClub() ? $this->titleLimit() : 1));
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'name_my' => $this->name_my,
            'description' => $this->description,
            'description_my' => $this->description_my,
            'kind' => $this->kind,
            'daily_rate' => round((float) $this->daily_rate, 2),
            'period_days' => $this->periodDays(),
            'title_limit' => $this->titleLimit(),
            'cycle_price' => $this->cyclePrice(),
            'currency' => $this->currency ?: config('atutu.shop.currency', 'MMK'),
            'club' => $this->isClub(),
        ];
    }
}
