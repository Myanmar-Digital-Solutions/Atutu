<?php

namespace App\Modules\Shop\Models;

use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    public const FULFILLMENT_DELIVERY = 'delivery';

    public const FULFILLMENT_PICKUP = 'pickup';

    public const FULFILLMENT_TYPES = [self::FULFILLMENT_DELIVERY, self::FULFILLMENT_PICKUP];

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SHIPPED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'number',
        'status',
        'payment_status',
        'fulfillment_type',
        'scheduled_for',
        'contact_phone',
        'subtotal',
        'shipping_fee',
        'discount_total',
        'membership_discount',
        'coupon_discount',
        'coupon_id',
        'coupon_code',
        'points_redeemed',
        'points_discount',
        'points_earned',
        'total',
        'currency',
        'payment_method_id',
        'shipping_address_id',
        'shipping_address',
        'shipping_details',
        'note',
        'discount_details',
        'placed_at',
        'payment_due_at',
        'stock_reserved_at',
        'stock_released_at',
        'paid_at',
        'points_awarded_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'shipping_fee' => 'integer',
            'discount_total' => 'integer',
            'membership_discount' => 'integer',
            'coupon_discount' => 'integer',
            'points_redeemed' => 'integer',
            'points_discount' => 'integer',
            'points_earned' => 'integer',
            'total' => 'integer',
            'shipping_address' => 'array',
            'shipping_details' => 'array',
            'discount_details' => 'array',
            'scheduled_for' => 'datetime',
            'placed_at' => 'datetime',
            'payment_due_at' => 'datetime',
            'stock_reserved_at' => 'datetime',
            'stock_released_at' => 'datetime',
            'paid_at' => 'datetime',
            'points_awarded_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function royaltySplits(): HasMany
    {
        return $this->hasMany(OrderItemRoyaltySplit::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(VendorShipment::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function couponRedemption(): HasOne
    {
        return $this->hasOne(CouponRedemption::class);
    }

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true);
    }

    public function canBePaid(): bool
    {
        return $this->payment_status === self::PAYMENT_UNPAID
            && in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true)
            && ($this->payment_due_at === null || $this->payment_due_at->isFuture());
    }

    public function hasReleasedStock(): bool
    {
        return $this->stock_released_at !== null;
    }

    public function isPickup(): bool
    {
        return $this->fulfillment_type === self::FULFILLMENT_PICKUP;
    }
}
