<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-time, dated reward a member holds. A voucher is scoped to a merchant, or
 * to the whole network when the merchant is null, and carries either a kyat value
 * or a points value.
 *
 * `redeemed_order_id` has no foreign key on purpose: Shop's orders table owns
 * checkout, and a deleted order must never delete a reward record.
 */
class RewardVoucher extends Model
{
    public const KIND_DISCOUNT = 'discount';

    public const KIND_CASH = 'cash';

    public const KIND_GIFT = 'gift';

    public const KIND_FREE_ITEM = 'free_item';

    /** @var list<string> */
    public const KINDS = [
        self::KIND_DISCOUNT,
        self::KIND_CASH,
        self::KIND_GIFT,
        self::KIND_FREE_ITEM,
    ];

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REDEEMED = 'redeemed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_REDEEMED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    public const ISSUER_ADMIN = 'admin';

    public const ISSUER_SYSTEM = 'system';

    public const ISSUER_POINTS_REDEMPTION = 'points_redemption';

    public const ISSUER_GIFT = 'gift';

    public const ISSUER_PROMOTION = 'promotion';

    /** @var list<string> */
    public const ISSUERS = [
        self::ISSUER_ADMIN,
        self::ISSUER_SYSTEM,
        self::ISSUER_POINTS_REDEMPTION,
        self::ISSUER_GIFT,
        self::ISSUER_PROMOTION,
    ];

    /** @var list<string> */
    protected $fillable = [
        'code',
        'user_id',
        'merchant_id',
        'outlet_id',
        'kind',
        'title',
        'title_my',
        'body',
        'value_amount',
        'value_points',
        'points_cost',
        'min_spend',
        'one_time',
        'status',
        'issued_at',
        'expires_at',
        'redeemed_at',
        'redeemed_outlet_id',
        'redeemed_order_id',
        'issued_by',
        'source_reference',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'merchant_id' => 'integer',
            'outlet_id' => 'integer',
            'value_amount' => 'integer',
            'value_points' => 'integer',
            'points_cost' => 'integer',
            'min_spend' => 'integer',
            'one_time' => 'boolean',
            'redeemed_outlet_id' => 'integer',
            'redeemed_order_id' => 'integer',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'redeemed_at' => 'datetime',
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

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(RewardOutlet::class, 'outlet_id');
    }

    public function redeemedOutlet(): BelongsTo
    {
        return $this->belongsTo(RewardOutlet::class, 'redeemed_outlet_id');
    }

    /**
     * @param  Builder<RewardVoucher>  $query
     * @return Builder<RewardVoucher>
     */
    public function scopeIssued(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ISSUED);
    }

    /**
     * @param  Builder<RewardVoucher>  $query
     * @return Builder<RewardVoucher>
     */
    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->whereNull('expires_at')
            ->orWhere('expires_at', '>', now()));
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}