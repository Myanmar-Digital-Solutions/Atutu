<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VendorOrder extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_HELD = 'held';

    public const PAYOUT_RELEASED = 'released';

    public const PAYOUT_REVERSED = 'reversed';

    public const FLOW = [
        self::STATUS_PENDING => 0,
        self::STATUS_PROCESSING => 1,
        self::STATUS_SHIPPED => 2,
        self::STATUS_DELIVERED => 3,
        self::STATUS_COMPLETED => 4,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'vendor_id',
        'number',
        'status',
        'payment_status',
        'payout_status',
        'subtotal',
        'discount_total',
        'seller_discount',
        'platform_discount',
        'shipping_fee',
        'total',
        'commission_total',
        'vendor_total',
        'currency',
        'shipping',
        'payout_release_at',
        'payout_released_at',
        'delivered_at',
        'completed_at',
        'cancelled_at',
        'refunded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'seller_discount' => 'integer',
            'platform_discount' => 'integer',
            'shipping_fee' => 'integer',
            'total' => 'integer',
            'commission_total' => 'integer',
            'vendor_total' => 'integer',
            'shipping' => 'array',
            'payout_release_at' => 'datetime',
            'payout_released_at' => 'datetime',
            'delivered_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'vendor_order_id');
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(VendorShipment::class, 'vendor_order_id');
    }

    public function returnRequest(): HasOne
    {
        return $this->hasOne(ShopReturnRequest::class, 'vendor_order_id')->latestOfMany();
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class, 'vendor_order_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,
            self::STATUS_REFUNDED,
        ]);
    }

    public function scopeDueForRelease(Builder $query): Builder
    {
        return $query->where('payout_status', self::PAYOUT_HELD)
            ->whereNotNull('payout_release_at')
            ->where('payout_release_at', '<=', now());
    }

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function canConfirmReceipt(): bool
    {
        return in_array($this->status, [self::STATUS_SHIPPED, self::STATUS_DELIVERED], true);
    }

    public function canCancel(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true);
    }

    public function canMoveTo(string $status): bool
    {
        if (in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_REFUNDED, self::STATUS_COMPLETED], true)) {
            return false;
        }

        return (self::FLOW[$status] ?? -1) > (self::FLOW[$this->status] ?? -1);
    }

    public function isHeld(): bool
    {
        return $this->payout_status === self::PAYOUT_HELD;
    }
}
