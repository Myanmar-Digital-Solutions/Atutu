<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A mobile operator the member can top up. Operators are rows rather than config
 * because adding a telco is a catalogue change an admin makes, not a deploy.
 */
class RewardTelcoOperator extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
        'name_my',
        'denominations',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'denominations' => 'array',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    /**
     * @param  Builder<RewardTelcoOperator>  $query
     * @return Builder<RewardTelcoOperator>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<RewardTelcoOperator>  $query
     * @return Builder<RewardTelcoOperator>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }

    /**
     * @return list<int>
     */
    public function denominationList(): array
    {
        return array_values(array_filter(
            array_map('intval', (array) ($this->denominations ?? [])),
            static fn (int $amount): bool => $amount > 0,
        ));
    }
}