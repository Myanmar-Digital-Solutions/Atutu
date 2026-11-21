<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketplaceListing extends Model
{
    public const TYPE_SELL = 'sell';

    public const TYPE_WANTED = 'wanted';

    public const LISTING_TYPES = [
        self::TYPE_SELL,
        self::TYPE_WANTED,
    ];

    public const MODE_PUBLIC = 'public';

    public const MODE_PRIVATE = 'private';

    public const SALE_MODES = [
        self::MODE_PUBLIC,
        self::MODE_PRIVATE,
    ];

    public const CONDITION_NEW = 'new';

    public const CONDITION_LIKE_NEW = 'like_new';

    public const CONDITION_GOOD = 'good';

    public const CONDITION_FAIR = 'fair';

    public const CONDITION_FOR_PARTS = 'for_parts';

    public const CONDITIONS = [
        self::CONDITION_NEW,
        self::CONDITION_LIKE_NEW,
        self::CONDITION_GOOD,
        self::CONDITION_FAIR,
        self::CONDITION_FOR_PARTS,
    ];

    public const PRICE_FIXED = 'fixed';

    public const PRICE_NEGOTIABLE = 'negotiable';

    public const PRICE_FREE = 'free';

    public const PRICE_CONTACT = 'contact';

    public const PRICE_TYPES = [
        self::PRICE_FIXED,
        self::PRICE_NEGOTIABLE,
        self::PRICE_FREE,
        self::PRICE_CONTACT,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_SOLD = 'sold';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_RESERVED,
        self::STATUS_SOLD,
        self::STATUS_PAUSED,
        self::STATUS_EXPIRED,
    ];

    /**
     * Statuses a seller may move a listing into from the app.
     */
    public const SELLER_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_RESERVED,
        self::STATUS_SOLD,
        self::STATUS_PAUSED,
    ];

    public const CATEGORY_VEHICLES = 'vehicles';

    public const CATEGORY_PHONES = 'phones';

    public const CATEGORY_ELECTRONICS = 'electronics';

    public const CATEGORY_COMPUTERS = 'computers';

    public const CATEGORY_HOME = 'home';

    public const CATEGORY_FASHION = 'fashion';

    public const CATEGORY_BEAUTY = 'beauty';

    public const CATEGORY_SPORTS = 'sports';

    public const CATEGORY_KIDS = 'kids';

    public const CATEGORY_PETS = 'pets';

    public const CATEGORY_PROPERTY = 'property';

    public const CATEGORY_BUSINESS = 'business';

    public const CATEGORY_SERVICES = 'services';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORIES = [
        self::CATEGORY_VEHICLES,
        self::CATEGORY_PHONES,
        self::CATEGORY_ELECTRONICS,
        self::CATEGORY_COMPUTERS,
        self::CATEGORY_HOME,
        self::CATEGORY_FASHION,
        self::CATEGORY_BEAUTY,
        self::CATEGORY_SPORTS,
        self::CATEGORY_KIDS,
        self::CATEGORY_PETS,
        self::CATEGORY_PROPERTY,
        self::CATEGORY_BUSINESS,
        self::CATEGORY_SERVICES,
        self::CATEGORY_OTHER,
    ];

    public const DELIVERY_PICKUP = 'pickup';

    public const DELIVERY_LOCAL = 'local_delivery';

    public const DELIVERY_SHIPPING = 'shipping';

    public const DELIVERY_OPTIONS = [
        self::DELIVERY_PICKUP,
        self::DELIVERY_LOCAL,
        self::DELIVERY_SHIPPING,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'title',
        'slug',
        'description',
        'listing_type',
        'sale_mode',
        'category',
        'condition',
        'price_type',
        'price',
        'currency',
        'brand',
        'model',
        'quantity',
        'location',
        'latitude',
        'longitude',
        'contact_phone',
        'contact_email',
        'delivery_options',
        'status',
        'is_featured',
        'views_count',
        'favorites_count',
        'offers_count',
        'expires_at',
        'sold_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'quantity' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'delivery_options' => 'array',
            'is_featured' => 'boolean',
            'views_count' => 'integer',
            'favorites_count' => 'integer',
            'offers_count' => 'integer',
            'expires_at' => 'datetime',
            'sold_at' => 'datetime',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(MarketplaceListingImage::class)->orderBy('position')->orderBy('id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(MarketplaceFavorite::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(MarketplaceOffer::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function isPrivate(): bool
    {
        return $this->sale_mode === self::MODE_PRIVATE;
    }

    public function isPublicMode(): bool
    {
        return ! $this->isPrivate();
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isVisible(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_RESERVED], true)
            && ! $this->isExpired();
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query
            ->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_RESERVED])
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()));
    }
}
