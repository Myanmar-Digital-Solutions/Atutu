<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeNegotiationOffer extends Model
{
    public const SIDE_BUYER = 'buyer';

    public const SIDE_SUPPLIER = 'supplier';

    public const TYPE_COUNTER_OFFER = 'counter_offer';

    public const TYPE_ACCEPT = 'accept';

    public const TYPE_DECLINE = 'decline';

    public const TYPE_MESSAGE = 'message';

    public const TYPES = [
        self::TYPE_COUNTER_OFFER,
        self::TYPE_ACCEPT,
        self::TYPE_DECLINE,
        self::TYPE_MESSAGE,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_DECLINED,
        self::STATUS_WITHDRAWN,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'negotiation_id',
        'quote_id',
        'user_id',
        'organization_id',
        'side',
        'type',
        'unit_price',
        'quantity',
        'delivery_days',
        'payment_terms',
        'incoterm',
        'currency',
        'currency_exponent',
        'total_amount',
        'notes',
        'status',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'quantity' => 'integer',
            'delivery_days' => 'integer',
            'currency_exponent' => 'integer',
            'total_amount' => 'integer',
            'responded_at' => 'datetime',
        ];
    }

    public function negotiation(): BelongsTo
    {
        return $this->belongsTo(TradeNegotiation::class, 'negotiation_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'quote_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
