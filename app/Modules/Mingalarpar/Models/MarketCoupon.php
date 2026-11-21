<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketCoupon extends Model
{
    protected $table = 'mingalarpar_market_coupons';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_VOID = 'void';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_USED,
        self::STATUS_EXPIRED,
        self::STATUS_VOID,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'redemption_id',
        'offer_id',
        'user_id',
        'code',
        'status',
        'expires_at',
        'used_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'redemption_id' => 'integer',
            'offer_id' => 'integer',
            'user_id' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(MarketRedemption::class, 'redemption_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && ! $this->isExpired();
    }
}
