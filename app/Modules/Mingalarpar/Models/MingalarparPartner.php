<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\MiniApps\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MingalarparPartner extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'business_id',
        'status',
        'tier_discounts',
        'max_discount',
        'min_spend',
        'monthly_limit_per_user',
        'daily_limit_per_user',
        'note',
        'joined_at',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tier_discounts' => 'array',
            'max_discount' => 'integer',
            'min_spend' => 'integer',
            'monthly_limit_per_user' => 'integer',
            'daily_limit_per_user' => 'integer',
            'joined_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(MingalarparRedemption::class, 'partner_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('status', self::STATUS_ACTIVE);
    }

    public function discountFor(string $tierKey, int $fallbackPercent): int
    {
        $overrides = $this->tier_discounts ?? [];

        if (! array_key_exists($tierKey, $overrides)) {
            return $fallbackPercent;
        }

        return max(0, min(100, (int) $overrides[$tierKey]));
    }

    public function isUsable(): bool
    {
        $business = $this->business;

        return $this->is_active
            && $this->status === self::STATUS_ACTIVE
            && $business !== null
            && ! $business->trashed()
            && $business->is_active;
    }
}
