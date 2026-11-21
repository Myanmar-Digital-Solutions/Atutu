<?php

namespace App\Modules\Mingalarpar\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class MarketOffer extends Model
{
    protected $table = 'mingalarpar_market_offers';

    use SoftDeletes;

    public const DISCOUNT_PERCENT = 'percent';

    public const DISCOUNT_FIXED = 'fixed';

    public const DISCOUNT_BOGO = 'bogo';

    public const DISCOUNT_FREE_ITEM = 'free_item';

    public const DISCOUNT_PACKAGE = 'package';

    public const DISCOUNT_PROMO_CODE = 'promo_code';

    public const DISCOUNT_CUSTOM = 'custom';

    public const DISCOUNT_TYPES = [
        self::DISCOUNT_PERCENT,
        self::DISCOUNT_FIXED,
        self::DISCOUNT_BOGO,
        self::DISCOUNT_FREE_ITEM,
        self::DISCOUNT_PACKAGE,
        self::DISCOUNT_PROMO_CODE,
        self::DISCOUNT_CUSTOM,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_PUBLISHED,
        self::STATUS_SCHEDULED,
        self::STATUS_EXPIRED,
        self::STATUS_SUSPENDED,
        self::STATUS_ARCHIVED,
    ];

    public const METHOD_QR = 'qr';

    public const METHOD_CODE = 'code';

    public const METHOD_MERCHANT_SCAN = 'merchant_scan';

    public const METHOD_ONLINE = 'online';

    public const REDEMPTION_METHODS = [
        self::METHOD_QR,
        self::METHOD_CODE,
        self::METHOD_MERCHANT_SCAN,
        self::METHOD_ONLINE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'merchant_id',
        'category_id',
        'title',
        'slug',
        'description',
        'terms',
        'discount_type',
        'discount_value',
        'original_price',
        'discounted_price',
        'max_discount',
        'min_spend',
        'redemption_method',
        'max_redemptions',
        'per_member_limit',
        'requires_membership',
        'min_tier_rank',
        'starts_at',
        'ends_at',
        'status',
        'review_note',
        'reviewed_at',
        'reviewed_by',
        'is_featured',
        'cover_url',
        'view_count',
        'redemption_count',
        'created_by',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'merchant_id' => 'integer',
            'category_id' => 'integer',
            'discount_value' => 'integer',
            'original_price' => 'integer',
            'discounted_price' => 'integer',
            'max_discount' => 'integer',
            'min_spend' => 'integer',
            'max_redemptions' => 'integer',
            'per_member_limit' => 'integer',
            'requires_membership' => 'boolean',
            'min_tier_rank' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'reviewed_by' => 'integer',
            'is_featured' => 'boolean',
            'view_count' => 'integer',
            'redemption_count' => 'integer',
            'created_by' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(MarketMerchant::class, 'merchant_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MarketCategory::class, 'category_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(MarketOfferMedia::class, 'offer_id')->orderBy('position');
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(
            MarketLocation::class,
            'mingalarpar_market_offer_locations',
            'offer_id',
            'location_id',
        )->withTimestamps();
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(MarketRedemption::class, 'offer_id');
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(MarketCoupon::class, 'offer_id');
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(MarketFavorite::class, 'offer_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        $now = now();

        return $query->published()
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>', $now));
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $query) use ($like): void {
            $query->where('title', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('terms', 'like', $like);
        });
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isAvailable(): bool
    {
        if (! $this->isPublished()) {
            return false;
        }

        $now = now();

        return ($this->starts_at === null || $this->starts_at->lte($now))
            && ($this->ends_at === null || $this->ends_at->gt($now));
    }
}
