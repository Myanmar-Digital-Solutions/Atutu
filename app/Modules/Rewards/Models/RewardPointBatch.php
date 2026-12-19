<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One earn, with its own expiry. Points expire "after a year at the end of the
 * equivalent month in which they were earned", which is a property of the earn
 * and not of the balance, so the balance alone cannot say which December the
 * points came from. Spends consume open batches first-in-first-out.
 */
class RewardPointBatch extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_EXHAUSTED = 'exhausted';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_WRITTEN_OFF = 'written_off';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_EXHAUSTED,
        self::STATUS_EXPIRED,
        self::STATUS_WRITTEN_OFF,
    ];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'loyalty_transaction_id',
        'merchant_id',
        'source',
        'original_points',
        'points',
        'earned_at',
        'expires_at',
        'status',
        'consumed_at',
        'expired_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'loyalty_transaction_id' => 'integer',
            'merchant_id' => 'integer',
            'original_points' => 'integer',
            'points' => 'integer',
            'earned_at' => 'datetime',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(RewardMerchant::class, 'merchant_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(LoyaltyTransaction::class, 'loyalty_transaction_id');
    }

    /**
     * @param  Builder<RewardPointBatch>  $query
     * @return Builder<RewardPointBatch>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * @param  Builder<RewardPointBatch>  $query
     * @return Builder<RewardPointBatch>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN)
            ->where('expires_at', '>', now())
            ->where('points', '>', 0);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function remainingDays(): int
    {
        return $this->expires_at === null
            ? PHP_INT_MAX
            : (int) now()->startOfDay()->diffInDays($this->expires_at->startOfDay(), false);
    }
}