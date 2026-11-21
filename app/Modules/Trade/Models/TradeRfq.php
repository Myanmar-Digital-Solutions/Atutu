<?php

namespace App\Modules\Trade\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeRfq extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_QUOTING = 'quoting';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_NEGOTIATING = 'negotiating';

    public const STATUS_AWARDED = 'awarded';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_QUOTING,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_NEGOTIATING,
        self::STATUS_AWARDED,
        self::STATUS_REJECTED,
        self::STATUS_CLOSED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_INVITED = 'invited';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_INVITED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'buyer_org_id',
        'buyer_user_id',
        'trade_category_id',
        'title',
        'description',
        'category',
        'currency',
        'currency_exponent',
        'destination_country',
        'destination_city',
        'incoterm',
        'required_certifications',
        'sample_required',
        'required_lead_days',
        'visibility',
        'deadline_at',
        'status',
        'awarded_quote_id',
        'conversation_id',
        'source_listing_id',
        'closed_at',
        'closed_by',
        'close_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'required_certifications' => 'array',
            'sample_required' => 'boolean',
            'required_lead_days' => 'integer',
            'deadline_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function buyerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_org_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function categoryRef(): BelongsTo
    {
        return $this->belongsTo(TradeCategory::class, 'trade_category_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TradeRfqItem::class, 'rfq_id')->orderBy('line_no');
    }

    public function invites(): HasMany
    {
        return $this->hasMany(TradeRfqInvite::class, 'rfq_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(TradeQuote::class, 'rfq_id');
    }

    public function awardedQuote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'awarded_quote_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sourceListing(): BelongsTo
    {
        return $this->belongsTo(TradeListing::class, 'source_listing_id');
    }

    public function negotiations(): HasMany
    {
        return $this->hasMany(TradeNegotiation::class, 'rfq_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isAcceptingQuotes(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_QUOTING, self::STATUS_NEGOTIATING], true)
            && ($this->deadline_at === null || $this->deadline_at->isFuture());
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_OPEN,
            self::STATUS_QUOTING,
            self::STATUS_NEGOTIATING,
        ])->where('visibility', self::VISIBILITY_PUBLIC)
            ->where(fn (Builder $query) => $query
                ->whereNull('deadline_at')
                ->orWhere('deadline_at', '>=', now()));
    }
}
