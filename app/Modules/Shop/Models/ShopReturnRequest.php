<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShopReturnRequest extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SHIPPED,
        self::STATUS_RECEIVED,
        self::STATUS_REFUNDED,
        self::STATUS_CANCELLED,
    ];

    public const REASON_CHANGED_MIND = 'changed_mind';

    public const REASON_WRONG_ITEM = 'wrong_item';

    public const REASON_DAMAGED = 'damaged';

    public const REASON_NOT_AS_DESCRIBED = 'not_as_described';

    public const REASON_MISSING_PARTS = 'missing_parts';

    public const REASON_OTHER = 'other';

    public const REASONS = [
        self::REASON_CHANGED_MIND,
        self::REASON_WRONG_ITEM,
        self::REASON_DAMAGED,
        self::REASON_NOT_AS_DESCRIBED,
        self::REASON_MISSING_PARTS,
        self::REASON_OTHER,
    ];

    public const REFUND_PENDING = 'pending';

    public const REFUND_REFUNDED = 'refunded';

    public const REFUND_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'order_id',
        'vendor_order_id',
        'user_id',
        'vendor_id',
        'status',
        'reason',
        'description',
        'evidence',
        'refund_amount',
        'refund_status',
        'tracking_number',
        'vendor_note',
        'admin_note',
        'requested_at',
        'approved_at',
        'rejected_at',
        'shipped_at',
        'received_at',
        'refunded_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'refund_amount' => 'integer',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'shipped_at' => 'datetime',
            'received_at' => 'datetime',
            'refunded_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function vendorOrder(): BelongsTo
    {
        return $this->belongsTo(VendorOrder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Users\Models\User::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShopReturnEvent::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShopReturnItem::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_REQUESTED,
            self::STATUS_APPROVED,
            self::STATUS_SHIPPED,
            self::STATUS_RECEIVED,
        ], true);
    }

    public function canBeCancelledByBuyer(): bool
    {
        return in_array($this->status, [self::STATUS_REQUESTED, self::STATUS_APPROVED], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_REQUESTED => 'Return requested',
            self::STATUS_APPROVED => 'Approved, waiting for return shipment',
            self::STATUS_REJECTED => 'Return rejected',
            self::STATUS_SHIPPED => 'Return item shipped',
            self::STATUS_RECEIVED => 'Item received, refund pending',
            self::STATUS_REFUNDED => 'Refunded',
            self::STATUS_CANCELLED => 'Return cancelled',
            default => $this->status,
        };
    }
}
