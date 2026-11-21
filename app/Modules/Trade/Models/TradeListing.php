<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeListing extends Model
{
    public const TYPE_B2B = 'b2b';

    public const TYPE_B2C = 'b2c';

    public const TYPE_MARKETPLACE = 'marketplace';

    public const TRADE_TYPES = [
        self::TYPE_B2B,
        self::TYPE_B2C,
        self::TYPE_MARKETPLACE,
    ];

    public const INTENT_OFFER = 'offer';

    public const INTENT_WANT = 'want';

    public const INTENTS = [
        self::INTENT_OFFER,
        self::INTENT_WANT,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_CLOSED,
    ];

    public const CATEGORY_AGRICULTURE = 'agriculture';

    public const CATEGORY_FOOD = 'food';

    public const CATEGORY_ELECTRONICS = 'electronics';

    public const CATEGORY_MACHINERY = 'machinery';

    public const CATEGORY_TEXTILES = 'textiles';

    public const CATEGORY_CONSTRUCTION = 'construction';

    public const CATEGORY_LOGISTICS = 'logistics';

    public const CATEGORY_SERVICES = 'services';

    public const CATEGORY_OTHER = 'other';

    public const LEAD_BUY = 'buy';

    public const LEAD_SELL = 'sell';

    public const LEAD_IMPORT = 'import';

    public const LEAD_EXPORT = 'export';

    public const LEAD_PARTNERSHIP = 'partnership';

    public const LEAD_DISTRIBUTION = 'distribution';

    public const LEAD_MANUFACTURING = 'manufacturing';

    public const LEAD_SERVICE = 'service';

    public const LEAD_TYPES = [
        self::LEAD_BUY,
        self::LEAD_SELL,
        self::LEAD_IMPORT,
        self::LEAD_EXPORT,
        self::LEAD_PARTNERSHIP,
        self::LEAD_DISTRIBUTION,
        self::LEAD_MANUFACTURING,
        self::LEAD_SERVICE,
    ];

    public const CATEGORIES = [
        self::CATEGORY_AGRICULTURE,
        self::CATEGORY_FOOD,
        self::CATEGORY_ELECTRONICS,
        self::CATEGORY_MACHINERY,
        self::CATEGORY_TEXTILES,
        self::CATEGORY_CONSTRUCTION,
        self::CATEGORY_LOGISTICS,
        self::CATEGORY_SERVICES,
        self::CATEGORY_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'title',
        'slug',
        'trade_type',
        'intent',
        'category',
        'description',
        'quantity',
        'unit',
        'price',
        'currency',
        'min_order',
        'location',
        'contact_phone',
        'contact_email',
        'image_url',
        'expires_at',
        'status',
        'is_featured',
        'views_count',
        'organization_id',
        'trade_product_id',
        'allow_rfq',
        'visibility',
        'terms',
        'lead_type',
        'converted_rfq_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'price' => 'integer',
            'min_order' => 'integer',
            'views_count' => 'integer',
            'is_featured' => 'boolean',
            'allow_rfq' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function tradeProduct(): BelongsTo
    {
        return $this->belongsTo(TradeProduct::class, 'trade_product_id');
    }

    public function convertedRfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'converted_rfq_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(TradeListingImage::class)
            ->orderBy('position')
            ->orderBy('id');
    }

    public function inquiries(): HasMany
    {
        return $this->hasMany(TradeInquiry::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()));
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function scopeLeads(Builder $query): Builder
    {
        return $query->whereNotNull('lead_type');
    }

    public function scopeLeadType(Builder $query, string $leadType): Builder
    {
        return $query->where('lead_type', $leadType);
    }

    public function isConverted(): bool
    {
        return $this->converted_rfq_id !== null;
    }
}
