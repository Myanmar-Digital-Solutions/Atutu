<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeTender extends Model
{
    public const METHOD_OPEN = 'open';

    public const METHOD_LIMITED = 'limited';

    public const METHOD_DIRECT = 'direct';

    public const METHODS = [self::METHOD_OPEN, self::METHOD_LIMITED, self::METHOD_DIRECT];

    public const EVALUATION_LOWEST_PRICE = 'lowest_price';

    public const EVALUATION_WEIGHTED = 'weighted_score';

    public const EVALUATION_METHODS = [self::EVALUATION_LOWEST_PRICE, self::EVALUATION_WEIGHTED];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_EVALUATING = 'evaluating';

    public const STATUS_AWARDED = 'awarded';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_CLOSED,
        self::STATUS_EVALUATING,
        self::STATUS_AWARDED,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    public const SOURCE_TENDER = 'tender';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'agency_org_id',
        'created_by',
        'title',
        'description',
        'method',
        'category',
        'budget',
        'currency',
        'currency_exponent',
        'submission_deadline_at',
        'opening_at',
        'evaluation_deadline_at',
        'evaluation_method',
        'evaluation_criteria',
        'eligibility',
        'requires_bid_bond',
        'bid_bond_amount',
        'status',
        'awarded_bid_id',
        'awarded_at',
        'awarded_by',
        'published_at',
        'published_by',
        'closed_at',
        'opened_at',
        'opened_by',
        'cancelled_at',
        'cancel_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget' => 'integer',
            'currency_exponent' => 'integer',
            'submission_deadline_at' => 'datetime',
            'opening_at' => 'datetime',
            'evaluation_deadline_at' => 'datetime',
            'evaluation_criteria' => 'array',
            'eligibility' => 'array',
            'requires_bid_bond' => 'boolean',
            'bid_bond_amount' => 'integer',
            'awarded_at' => 'datetime',
            'published_at' => 'datetime',
            'closed_at' => 'datetime',
            'opened_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'agency_org_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function awarder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'awarded_by');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(TradeTenderLot::class, 'tender_id')->orderBy('lot_no');
    }

    public function bids(): HasMany
    {
        return $this->hasMany(TradeTenderBid::class, 'tender_id');
    }

    public function awardedBid(): BelongsTo
    {
        return $this->belongsTo(TradeTenderBid::class, 'awarded_bid_id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(TradeTenderEvaluation::class, 'tender_id');
    }

    public function clarifications(): HasMany
    {
        return $this->hasMany(TradeTenderClarification::class, 'tender_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(TradeOrder::class, 'tender_id');
    }

    public function isOpened(): bool
    {
        return $this->opened_at !== null;
    }

    public function isAcceptingBids(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->submission_deadline_at !== null
            && $this->submission_deadline_at->isFuture();
    }

    public function isPublic(): bool
    {
        return in_array($this->status, [
            self::STATUS_PUBLISHED,
            self::STATUS_CLOSED,
            self::STATUS_EVALUATING,
            self::STATUS_AWARDED,
            self::STATUS_FAILED,
        ], true);
    }
}
