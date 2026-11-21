<?php

namespace App\Modules\Trade\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TradeQuote extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_REVISED = 'revised';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SENT,
        self::STATUS_REVISED,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_EXPIRED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rfq_id',
        'supplier_org_id',
        'created_by',
        'currency',
        'currency_exponent',
        'incoterm',
        'subtotal',
        'shipping_cost',
        'total_amount',
        'lead_time_days',
        'valid_until',
        'payment_terms',
        'sample_available',
        'notes',
        'status',
        'supersedes_quote_id',
        'conversation_id',
        'sent_at',
        'accepted_at',
        'accepted_by',
        'rejected_at',
        'rejection_reason',
        'withdrawn_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'subtotal' => 'integer',
            'shipping_cost' => 'integer',
            'total_amount' => 'integer',
            'lead_time_days' => 'integer',
            'valid_until' => 'datetime',
            'sample_available' => 'boolean',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'rfq_id');
    }

    public function supplierOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'supplier_org_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TradeQuoteItem::class, 'quote_id')->orderBy('line_no');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_quote_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_quote_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function negotiation(): HasOne
    {
        return $this->hasOne(TradeNegotiation::class, 'quote_id');
    }

    public function order(): HasOne
    {
        return $this->hasOne(TradeOrder::class, 'quote_id');
    }

    public function isSent(): bool
    {
        return in_array($this->status, [self::STATUS_SENT, self::STATUS_REVISED], true);
    }

    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->isPast();
    }

    public function canBeAccepted(): bool
    {
        return $this->isSent() && ! $this->isExpired();
    }
}
