<?php

namespace App\Modules\Trade\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeNegotiation extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_COUNTER_OFFERED = 'counter_offered';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_COUNTER_OFFERED,
        self::STATUS_ACCEPTED,
        self::STATUS_DECLINED,
        self::STATUS_CLOSED,
    ];

    public const SUBJECT_PRICE = 'price';

    public const SUBJECT_QUANTITY = 'quantity';

    public const SUBJECT_DELIVERY = 'delivery';

    public const SUBJECT_PAYMENT_TERMS = 'payment_terms';

    public const SUBJECT_MIXED = 'mixed';

    public const SUBJECTS = [
        self::SUBJECT_PRICE,
        self::SUBJECT_QUANTITY,
        self::SUBJECT_DELIVERY,
        self::SUBJECT_PAYMENT_TERMS,
        self::SUBJECT_MIXED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rfq_id',
        'quote_id',
        'buyer_org_id',
        'supplier_org_id',
        'conversation_id',
        'subject',
        'status',
        'opened_by',
        'last_offer_id',
        'accepted_offer_id',
        'opened_at',
        'closed_at',
        'closed_by',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'rfq_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'quote_id');
    }

    public function buyerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_org_id');
    }

    public function supplierOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'supplier_org_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(TradeNegotiationOffer::class, 'negotiation_id')->latest('id');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_COUNTER_OFFERED], true);
    }
}
