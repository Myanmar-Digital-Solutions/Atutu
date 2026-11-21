<?php

namespace App\Modules\Shop\Models;

use App\Modules\Shop\Exceptions\CouponException;
use App\Modules\Shop\Models\Concerns\MatchesProductScope;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Coupon extends Model
{
    use MatchesProductScope;

    public const ISSUER_PLATFORM = 'platform';

    public const ISSUER_VENDOR = 'vendor';

    public const ISSUERS = [self::ISSUER_PLATFORM, self::ISSUER_VENDOR];

    public const TYPE_PERCENT = 'percent';

    public const TYPE_FIXED = 'fixed';

    public const TYPES = [self::TYPE_PERCENT, self::TYPE_FIXED];

    public const APPLIES_ALL = 'all';

    public const APPLIES_CATEGORY = 'category';

    public const APPLIES_PRODUCT = 'product';

    public const APPLIES_VENDOR = 'vendor';

    public const SCOPES = [
        self::APPLIES_ALL,
        self::APPLIES_CATEGORY,
        self::APPLIES_PRODUCT,
        self::APPLIES_VENDOR,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        'issuer',
        'created_by',
        'type',
        'value',
        'min_subtotal',
        'max_discount',
        'usage_limit',
        'per_user_limit',
        'members_only',
        'used_count',
        'applies_to',
        'shop_category_id',
        'product_id',
        'vendor_id',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'min_subtotal' => 'integer',
            'max_discount' => 'integer',
            'usage_limit' => 'integer',
            'per_user_limit' => 'integer',
            'members_only' => 'boolean',
            'used_count' => 'integer',
            'created_by' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function setCodeAttribute(string $value): void
    {
        $this->attributes['code'] = strtoupper(trim($value));
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'shop_category_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    public function scopeIssuedBy(Builder $query, string $issuer): Builder
    {
        return $query->where('issuer', $issuer);
    }

    public function scopeForVendor(Builder $query, int $vendorId): Builder
    {
        return $query->where('vendor_id', $vendorId);
    }

    public function isPlatformIssued(): bool
    {
        return ($this->issuer ?? self::ISSUER_PLATFORM) === self::ISSUER_PLATFORM;
    }

    public function isVendorIssued(): bool
    {
        return $this->issuer === self::ISSUER_VENDOR;
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>=', $now));
    }

    public function isPercent(): bool
    {
        return $this->type === self::TYPE_PERCENT;
    }

    public function hasRemainingUses(): bool
    {
        return $this->usage_limit === null || $this->used_count < $this->usage_limit;
    }

    public function remainingUses(): ?int
    {
        if ($this->usage_limit === null) {
            return null;
        }

        return max(0, (int) $this->usage_limit - (int) $this->used_count);
    }

    public function usesBy(User $user): int
    {
        if (array_key_exists('user_redemptions_count', $this->attributes)) {
            return (int) $this->attributes['user_redemptions_count'];
        }

        return $this->redemptions()->where('user_id', $user->id)->count();
    }

    public function limitReachedFor(User $user): bool
    {
        if ($this->per_user_limit === null) {
            return false;
        }

        return $this->usesBy($user) >= $this->per_user_limit;
    }

    /**
     * Machine-checkable reason the coupon cannot be redeemed right now, if any.
     *
     * @return array{reason: string, message: string}|null
     */
    public function availabilityFor(User $user, bool $isMember): ?array
    {
        if (! $this->is_active) {
            return $this->reason(CouponException::INACTIVE);
        }

        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return $this->reason(CouponException::NOT_STARTED);
        }

        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return $this->reason(CouponException::EXPIRED);
        }

        if (! $this->hasRemainingUses()) {
            return $this->reason(CouponException::USAGE_LIMIT);
        }

        if ($this->limitReachedFor($user)) {
            return $this->reason(CouponException::USER_LIMIT);
        }

        if ($this->members_only && ! $isMember) {
            return $this->reason(CouponException::MEMBERS_ONLY);
        }

        if ($this->vendor_id !== null) {
            $vendor = $this->relationLoaded('vendor') ? $this->vendor : $this->vendor()->first();

            if ($vendor === null || ! $vendor->isActive()) {
                return $this->reason(CouponException::SELLER_UNAVAILABLE);
            }
        }

        return null;
    }

    /**
     * Lifecycle bucket used by the customer coupon wallet.
     */
    public function userStatus(User $user): string
    {
        if ($this->usesBy($user) > 0) {
            return 'used';
        }

        if ($this->is_active === false) {
            return 'paused';
        }

        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return 'expired';
        }

        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return 'upcoming';
        }

        return 'available';
    }

    /**
     * @return array{reason: string, message: string}
     */
    private function reason(string $reason): array
    {
        return [
            'reason' => $reason,
            'message' => CouponException::MESSAGES[$reason] ?? CouponException::MESSAGES[CouponException::INVALID_CODE],
        ];
    }

    public function label(): string
    {
        return $this->isPercent()
            ? $this->value.'% off'
            : number_format($this->value).' off';
    }

    public function discountFor(int $eligibleAmount): int
    {
        if ($eligibleAmount <= 0) {
            return 0;
        }

        $amount = $this->isPercent()
            ? intdiv($eligibleAmount * min(100, max(0, $this->value)), 100)
            : min((int) $this->value, $eligibleAmount);

        if ($this->max_discount !== null) {
            $amount = min($amount, (int) $this->max_discount);
        }

        return max(0, $amount);
    }
}
