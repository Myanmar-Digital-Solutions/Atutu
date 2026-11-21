<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeDispute extends Model
{
    public const REASON_QUALITY = 'quality';

    public const REASON_QUANTITY = 'quantity';

    public const REASON_LATE_DELIVERY = 'late_delivery';

    public const REASON_DAMAGE = 'damage';

    public const REASON_NOT_AS_DESCRIBED = 'not_as_described';

    public const REASON_PAYMENT = 'payment';

    public const REASON_OTHER = 'other';

    public const REASONS = [
        self::REASON_QUALITY,
        self::REASON_QUANTITY,
        self::REASON_LATE_DELIVERY,
        self::REASON_DAMAGE,
        self::REASON_NOT_AS_DESCRIBED,
        self::REASON_PAYMENT,
        self::REASON_OTHER,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_AWAITING_SELLER = 'awaiting_seller';

    public const STATUS_AWAITING_BUYER = 'awaiting_buyer';

    public const STATUS_RESOLVED_REFUND = 'resolved_refund';

    public const STATUS_RESOLVED_RELEASE = 'resolved_release';

    public const STATUS_RESOLVED_SPLIT = 'resolved_split';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_AWAITING_SELLER,
        self::STATUS_AWAITING_BUYER,
    ];

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_AWAITING_SELLER,
        self::STATUS_AWAITING_BUYER,
        self::STATUS_RESOLVED_REFUND,
        self::STATUS_RESOLVED_RELEASE,
        self::STATUS_RESOLVED_SPLIT,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
    ];

    public const RESOLUTIONS = ['refund', 'release', 'split'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'opened_by_user_id',
        'opened_by_org_id',
        'against_org_id',
        'reason_code',
        'description',
        'claimed_amount',
        'status',
        'resolution',
        'resolution_note',
        'resolved_by',
        'resolved_at',
        'escrow_frozen_at',
        'sla_due_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'claimed_amount' => 'integer',
            'resolved_at' => 'datetime',
            'escrow_frozen_at' => 'datetime',
            'sla_due_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function openerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'opened_by_org_id');
    }

    public function againstOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'against_org_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(TradeDisputeEvidence::class, 'dispute_id')->oldest('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
