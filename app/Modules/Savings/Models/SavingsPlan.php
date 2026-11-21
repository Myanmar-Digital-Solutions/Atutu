<?php

namespace App\Modules\Savings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SavingsPlan extends Model
{
    public const TYPE_FLEXI = 'flexi';

    public const TYPE_LOCK = 'lock';

    public const BASIS_ANNUAL = 'annual';

    public const BASIS_TERM = 'term';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        'type',
        'term_days',
        'interest_bps',
        'interest_basis',
        'min_amount',
        'max_amount',
        'currency',
        'allow_early_withdrawal',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'term_days' => 'integer',
            'interest_bps' => 'integer',
            'min_amount' => 'integer',
            'max_amount' => 'integer',
            'allow_early_withdrawal' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(SavingsAccount::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isFlexi(): bool
    {
        return $this->type === self::TYPE_FLEXI;
    }
}
