<?php

namespace App\Modules\Trade\Models;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeProduct extends Model
{
    public const CHANNEL_B2C = 'b2c';

    public const CHANNEL_B2B = 'b2b';

    public const CHANNEL_BOTH = 'both';

    public const CHANNELS = [
        self::CHANNEL_B2C,
        self::CHANNEL_B2B,
        self::CHANNEL_BOTH,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_ARCHIVED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'shop_product_id',
        'item_id',
        'trade_category_id',
        'title',
        'slug',
        'category',
        'description',
        'unit',
        'moq',
        'currency',
        'currency_exponent',
        'price_min',
        'price_max',
        'lead_time_days',
        'incoterms',
        'hs_code',
        'origin_country',
        'port_of_loading',
        'packaging',
        'attributes',
        'images',
        'certifications',
        'sample_available',
        'sample_price',
        'channel',
        'status',
        'is_featured',
        'views_count',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'moq' => 'integer',
            'currency_exponent' => 'integer',
            'price_min' => 'integer',
            'price_max' => 'integer',
            'lead_time_days' => 'integer',
            'incoterms' => 'array',
            'attributes' => 'array',
            'images' => 'array',
            'certifications' => 'array',
            'sample_available' => 'boolean',
            'sample_price' => 'integer',
            'is_featured' => 'boolean',
            'views_count' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function shopProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'shop_product_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function categoryRef(): BelongsTo
    {
        return $this->belongsTo(TradeCategory::class, 'trade_category_id');
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(TradeProductTier::class, 'product_id')->orderBy('min_qty');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeChannel(Builder $query, string $channel): Builder
    {
        return $query->whereIn('channel', [$channel, self::CHANNEL_BOTH]);
    }

    public function priceForQuantity(int $quantity): ?int
    {
        $tiers = $this->relationLoaded('tiers') ? $this->tiers : $this->tiers()->get();

        foreach ($tiers as $tier) {
            if ($quantity >= $tier->min_qty && ($tier->max_qty === null || $quantity <= $tier->max_qty)) {
                return (int) $tier->unit_price;
            }
        }

        return $tiers->last()?->unit_price !== null ? (int) $tiers->last()->unit_price : null;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
