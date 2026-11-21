<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MingalarparOffer extends Model
{
    public const KIND_STANDARD = 'standard';

    public const KIND_PROMOTIONAL = 'promotional';

    public const KIND_SEASONAL = 'seasonal';

    public const KINDS = [
        self::KIND_STANDARD,
        self::KIND_PROMOTIONAL,
        self::KIND_SEASONAL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tier_id',
        'name',
        'slug',
        'description',
        'kind',
        'price',
        'currency',
        'duration_days',
        'bonus_discount_percent',
        'starts_at',
        'ends_at',
        'quota',
        'per_user_limit',
        'image_url',
        'terms',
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
            'bonus_discount_percent' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'quota' => 'integer',
            'per_user_limit' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(MingalarparTier::class, 'tier_id');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(MingalarparCard::class, 'offer_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        $now = now();

        return $query->active()
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>', $now));
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('price');
    }

    public function isStandard(): bool
    {
        return $this->kind === self::KIND_STANDARD;
    }

    public function isSeasonal(): bool
    {
        return $this->kind === self::KIND_SEASONAL;
    }

    public function isPromotional(): bool
    {
        return $this->kind === self::KIND_PROMOTIONAL;
    }
}
