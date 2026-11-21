<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MarketRedemption extends Model
{
    protected $table = 'mingalarpar_market_redemptions';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PENDING,
        self::STATUS_COMPLETED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
        self::STATUS_VOIDED,
    ];

    public const OPEN_STATUSES = [self::STATUS_ACTIVE];

    public const COUNTED_STATUSES = [self::STATUS_ACTIVE, self::STATUS_PENDING, self::STATUS_COMPLETED];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'merchant_id',
        'offer_id',
        'location_id',
        'tier_key',
        'tier_name',
        'sequence',
        'status',
        'bill_amount',
        'bill_proof_path',
        'bill_submitted_at',
        'bill_reviewed_at',
        'bill_reviewed_by',
        'bill_review_note',
        'discount_amount',
        'final_amount',
        'currency',
        'token_hash',
        'expires_at',
        'validated_by_user_id',
        'validated_at',
        'completed_at',
        'cancelled_at',
        'voided_at',
        'void_reason',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'merchant_id' => 'integer',
            'offer_id' => 'integer',
            'location_id' => 'integer',
            'sequence' => 'integer',
            'bill_amount' => 'integer',
            'bill_submitted_at' => 'datetime',
            'bill_reviewed_at' => 'datetime',
            'bill_reviewed_by' => 'integer',
            'discount_amount' => 'integer',
            'final_amount' => 'integer',
            'expires_at' => 'datetime',
            'validated_by_user_id' => 'integer',
            'validated_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voided_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(MarketMerchant::class, 'merchant_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(MarketOffer::class, 'offer_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(MarketLocation::class, 'location_id');
    }

    public function coupon(): HasOne
    {
        return $this->hasOne(MarketCoupon::class, 'redemption_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MarketRedemptionEvent::class, 'redemption_id')->orderBy('id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by_user_id');
    }

    public function billReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bill_reviewed_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
