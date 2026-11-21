<?php

namespace App\Modules\Shop\Models;

use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_REJECTED,
    ];

    public const TYPE_SHOP = 'shop';

    public const TYPE_RESTAURANT = 'restaurant';

    public const TYPE_ARTIST = 'artist';

    public const TYPES = [self::TYPE_SHOP, self::TYPE_RESTAURANT, self::TYPE_ARTIST];

    /**
     * Social channels a seller can publish on the shop profile.
     *
     * @var list<string>
     */
    public const SOCIAL_LINKS = [
        'facebook',
        'telegram',
        'instagram',
        'tiktok',
        'website',
    ];

    public const PAYOUT_WALLET = 'wallet';

    public const PAYOUT_KBZPAY = 'kbzpay';

    public const PAYOUT_WAVEPAY = 'wavepay';

    public const PAYOUT_BANK = 'bank';

    public const PAYOUT_METHODS = [
        self::PAYOUT_WALLET,
        self::PAYOUT_KBZPAY,
        self::PAYOUT_WAVEPAY,
        self::PAYOUT_BANK,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'description',
        'logo_url',
        'phone',
        'viber',
        'telegram',
        'facebook',
        'instagram',
        'tiktok',
        'website',
        'nrc_number',
        'nrc_image_path',
        'address',
        'city',
        'payout_method',
        'payout_account_name',
        'payout_account_number',
        'shipping_fee',
        'free_shipping_threshold',
        'delivery_note',
        'cuisines',
        'delivery_minutes',
        'is_featured',
        'status',
        'vendor_type',
        'artist_genre',
        'artist_verified_at',
        'accepts_orders',
        'preparation_minutes',
        'min_order_amount',
        'pickup_enabled',
        'delivery_enabled',
        'is_verified',
        'commission_rate',
        'seller_policy_accepted_at',
        'application_submitted_at',
        'application_note',
        'approved_at',
        'rejected_at',
        'registration_fee',
        'registration_paid_at',
        'registration_payment_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commission_rate' => 'integer',
            'shipping_fee' => 'integer',
            'free_shipping_threshold' => 'integer',
            'cuisines' => 'array',
            'delivery_minutes' => 'integer',
            'is_featured' => 'boolean',
            'accepts_orders' => 'boolean',
            'preparation_minutes' => 'integer',
            'min_order_amount' => 'integer',
            'pickup_enabled' => 'boolean',
            'delivery_enabled' => 'boolean',
            'is_verified' => 'boolean',
            'artist_verified_at' => 'datetime',
            'seller_policy_accepted_at' => 'datetime',
            'application_submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'registration_fee' => 'integer',
            'registration_paid_at' => 'datetime',
            'registration_payment_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class)
            ->withTimestamps()
            ->orderBy('businesses.id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function musicTips(): HasMany
    {
        return $this->hasMany(MusicTip::class);
    }

    public function musicRoyaltyEntries(): HasMany
    {
        return $this->hasMany(MusicRoyaltyEntry::class);
    }

    public function followers(): HasMany
    {
        return $this->hasMany(ShopFollow::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(ShopCategory::class)->orderBy('position')->orderBy('id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(VendorShipment::class);
    }

    public function businessSubscriptions(): HasMany
    {
        return $this->hasMany(BusinessSubscription::class);
    }

    public function businessAddonPurchases(): HasMany
    {
        return $this->hasMany(BusinessAddonPurchase::class);
    }

    public function businessBroadcasts(): HasMany
    {
        return $this->hasMany(BusinessBroadcast::class);
    }

    public function isArtist(): bool
    {
        return ($this->vendor_type ?? self::TYPE_SHOP) === self::TYPE_ARTIST;
    }

    /**
     * A shop becomes an artist profile once it publishes at least one active
     * track, regardless of the vendor type it signed up with.
     */
    public function publishesMusic(): bool
    {
        if ($this->relationLoaded('products')) {
            return $this->products->contains(
                fn (Product $product): bool => $product->isMusic() && $product->is_active,
            );
        }

        return $this->products()
            ->where('product_type', Product::TYPE_MUSIC)
            ->where('is_active', true)
            ->exists();
    }

    public static function platformFeePercent(): int
    {
        return max(0, min(100, (int) config('atutu.shop.platform_fee_percent', 10)));
    }

    /**
     * The shop's own override when set, otherwise the platform-wide fee.
     */
    public function effectiveCommissionRate(): int
    {
        return $this->commission_rate === null
            ? self::platformFeePercent()
            : max(0, min(100, (int) $this->commission_rate));
    }

    public function hasCommissionOverride(): bool
    {
        return $this->commission_rate !== null;
    }

    public function effectiveShippingFee(): int
    {
        if ($this->shipping_fee !== null) {
            return self::boundedShippingFee((int) $this->shipping_fee);
        }

        return self::boundedShippingFee((int) config('atutu.shop.shipping_fee', 0));
    }

    /**
     * Admins bound checkout delivery fees from Settings > Shop. A zero fee is
     * a free-delivery choice and stays free; 0 bounds disable that side.
     */
    public static function boundedShippingFee(int $fee): int
    {
        if ($fee <= 0) {
            return 0;
        }

        $min = max(0, (int) config('atutu.shop.delivery_fee_min', 0));
        $max = max(0, (int) config('atutu.shop.delivery_fee_max', 0));

        if ($min > 0) {
            $fee = max($fee, $min);
        }

        if ($max > 0) {
            $fee = min($fee, $max);
        }

        return max(0, $fee);
    }

    /**
     * Buyer-facing delivery estimate: the kitchen prep time plus the ride,
     * unless the restaurant published its own end-to-end estimate.
     */
    public function estimatedDeliveryMinutes(): int
    {
        if ($this->delivery_minutes !== null) {
            return max(1, (int) $this->delivery_minutes);
        }

        return max(1, (int) ($this->preparation_minutes ?? 20) + 15);
    }

    /**
     * @return list<string>
     */
    public function cuisineList(): array
    {
        return array_values(array_filter(array_map(
            static fn ($cuisine): string => trim((string) $cuisine),
            (array) ($this->cuisines ?? []),
        )));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeRestaurant(Builder $query): Builder
    {
        return $query->where('vendor_type', self::TYPE_RESTAURANT);
    }

    public function isRestaurant(): bool
    {
        return $this->vendor_type === self::TYPE_RESTAURANT;
    }

    /**
     * A restaurant is only open for orders when the seller is active, has not
     * paused the kitchen and the platform has not suspended the storefront.
     */
    public function canAcceptOrders(): bool
    {
        return $this->isActive() && $this->accepts_orders !== false;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function canSell(): bool
    {
        return $this->isActive();
    }

    public function hasNrcImage(): bool
    {
        return $this->nrc_image_path !== null && trim($this->nrc_image_path) !== '';
    }

    public function hasPaidRegistrationFee(): bool
    {
        return $this->registration_paid_at !== null;
    }

    public function hasContactChannel(): bool
    {
        foreach (self::SOCIAL_LINKS as $link) {
            if ($this->{$link} !== null && trim((string) $this->{$link}) !== '') {
                return true;
            }
        }

        return false;
    }

    public function hasActiveBusiness(): bool
    {
        return $this->businesses()->where('businesses.is_active', true)->exists();
    }
}
