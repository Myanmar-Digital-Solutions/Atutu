<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TradeOrder extends Model
{
    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_FUNDED = 'funded';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY_TO_SHIP = 'ready_to_ship';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_PENDING_PAYMENT,
        self::STATUS_FUNDED,
        self::STATUS_PROCESSING,
        self::STATUS_READY_TO_SHIP,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
        self::STATUS_ACCEPTED,
        self::STATUS_COMPLETED,
        self::STATUS_DISPUTED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_DEPOSIT = 'deposit_paid';

    public const PAYMENT_FUNDED = 'funded';

    public const PAYMENT_RELEASED = 'released';

    public const PAYMENT_REFUNDED = 'refunded';

    public const PAYMENT_EXTERNAL = 'paid_external';

    public const ESCROW_NONE = 'none';

    public const ESCROW_FUNDED = 'funded';

    public const ESCROW_PARTIALLY_RELEASED = 'partially_released';

    public const ESCROW_RELEASED = 'released';

    public const ESCROW_FROZEN = 'frozen';

    public const ESCROW_REFUNDED = 'refunded';

    public const MODE_B2B = 'b2b';

    public const MODE_B2C = 'b2c';

    public const MODE_G2B = 'g2b';

    public const MODE_G2G = 'g2g';

    public const SOURCE_PRODUCT = 'product';

    public const SOURCE_LISTING = 'listing';

    public const SOURCE_QUOTE = 'quote';

    public const SOURCE_TENDER = 'tender';

    public const SOURCE_G2G = 'g2g_agreement';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'mode',
        'buyer_org_id',
        'seller_org_id',
        'buyer_user_id',
        'seller_user_id',
        'source_type',
        'source_id',
        'quote_id',
        'tender_id',
        'tender_bid_id',
        'g2g_agreement_id',
        'contract_id',
        'currency',
        'currency_exponent',
        'fx_rate',
        'settlement_currency',
        'settlement_amount',
        'subtotal',
        'shipping_fee',
        'insurance_fee',
        'inspection_fee',
        'discount_total',
        'total',
        'deposit_amount',
        'balance_amount',
        'commission_bps',
        'commission_amount',
        'incoterm',
        'payment_terms',
        'shipping_method',
        'destination_country',
        'destination_city',
        'destination_address',
        'status',
        'payment_status',
        'escrow_status',
        'requires_approval',
        'approved_at',
        'approved_by',
        'placed_at',
        'funded_at',
        'processing_at',
        'shipped_at',
        'delivered_at',
        'accepted_at',
        'completed_at',
        'cancelled_at',
        'cancel_reason',
        'cancelled_by',
        'expected_ship_at',
        'counterparty_approved_at',
        'counterparty_approved_by',
        'grn_recorded_at',
        'treasury_reference',
        'treasury_paid_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'fx_rate' => 'decimal:8',
            'settlement_amount' => 'integer',
            'subtotal' => 'integer',
            'shipping_fee' => 'integer',
            'insurance_fee' => 'integer',
            'inspection_fee' => 'integer',
            'discount_total' => 'integer',
            'total' => 'integer',
            'deposit_amount' => 'integer',
            'balance_amount' => 'integer',
            'commission_bps' => 'integer',
            'commission_amount' => 'integer',
            'requires_approval' => 'boolean',
            'approved_at' => 'datetime',
            'placed_at' => 'datetime',
            'funded_at' => 'datetime',
            'processing_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'accepted_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expected_ship_at' => 'datetime',
            'counterparty_approved_at' => 'datetime',
            'grn_recorded_at' => 'datetime',
            'treasury_paid_at' => 'datetime',
        ];
    }

    public function buyerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'buyer_org_id');
    }

    public function sellerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'seller_org_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'quote_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(TradeContract::class, 'contract_id');
    }

    public function tender(): BelongsTo
    {
        return $this->belongsTo(TradeTender::class, 'tender_id');
    }

    public function tenderBid(): BelongsTo
    {
        return $this->belongsTo(TradeTenderBid::class, 'tender_bid_id');
    }

    public function g2gAgreement(): BelongsTo
    {
        return $this->belongsTo(TradeG2gAgreement::class, 'g2g_agreement_id');
    }

    public function counterpartyApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counterparty_approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TradeOrderItem::class, 'order_id')->orderBy('line_no');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(TradeOrderMilestone::class, 'order_id')->orderBy('sequence');
    }

    public function escrowHold(): HasOne
    {
        return $this->hasOne(TradeEscrowHold::class, 'order_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(TradeShipment::class, 'order_id')->latest();
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(TradeDispute::class, 'order_id')->latest();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(TradeReview::class, 'order_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(TradeDocument::class, 'order_id')->latest();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isParticipant(User $user): bool
    {
        return (int) $this->buyer_user_id === (int) $user->id
            || (int) $this->seller_user_id === (int) $user->id;
    }

    public function isFundable(): bool
    {
        return $this->status === self::STATUS_PENDING_PAYMENT
            && $this->payment_status === self::PAYMENT_UNPAID
            && $this->escrow_status === self::ESCROW_NONE;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING_APPROVAL,
            self::STATUS_PENDING_PAYMENT,
            self::STATUS_FUNDED,
            self::STATUS_PROCESSING,
            self::STATUS_READY_TO_SHIP,
        ], true);
    }

    public function isEscrowActive(): bool
    {
        return in_array($this->escrow_status, [
            self::ESCROW_FUNDED,
            self::ESCROW_PARTIALLY_RELEASED,
        ], true);
    }

    public function isGovernment(): bool
    {
        return in_array($this->mode, [self::MODE_G2B, self::MODE_G2G], true);
    }

    public function isTreasuryPaid(): bool
    {
        return $this->treasury_paid_at !== null
            || $this->payment_status === self::PAYMENT_EXTERNAL;
    }

    public function hasGrn(): bool
    {
        return $this->grn_recorded_at !== null;
    }
}
