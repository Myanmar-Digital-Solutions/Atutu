<?php

namespace App\Modules\Mingalarpar\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MarketMerchant extends Model
{
    protected $table = 'mingalarpar_market_merchants';

    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SUSPENDED,
        self::STATUS_INACTIVE,
    ];

    public const VERIFICATION_UNVERIFIED = 'unverified';

    public const VERIFICATION_PENDING = 'pending';

    public const VERIFICATION_VERIFIED = 'verified';

    public const VERIFICATION_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'business_id',
        'owner_user_id',
        'name',
        'slug',
        'description',
        'logo_url',
        'cover_url',
        'phone',
        'email',
        'website',
        'status',
        'verification_status',
        'review_note',
        'approved_at',
        'approved_by',
        'suspended_at',
        'is_featured',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'business_id' => 'integer',
            'owner_user_id' => 'integer',
            'approved_at' => 'datetime',
            'approved_by' => 'integer',
            'suspended_at' => 'datetime',
            'is_featured' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $merchant): void {
            $merchant->public_id ??= (string) Str::ulid();
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(MarketMerchantUser::class, 'merchant_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(MarketLocation::class, 'merchant_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(MarketOffer::class, 'merchant_id');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(MarketRedemption::class, 'merchant_id');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->approved();
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function canManage(User $user): bool
    {
        if ($user->isAdmin() || $this->owner_user_id === $user->id) {
            return true;
        }

        return $this->staff()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();
    }
}
