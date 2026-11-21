<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorShipment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_PREPARING = 'preparing';

    public const STATUS_READY = 'ready';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SHIPPED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_ACCEPTED,
        self::STATUS_PREPARING,
        self::STATUS_READY,
        self::STATUS_REJECTED,
    ];

    public const FLOW = [
        self::STATUS_PENDING => 0,
        self::STATUS_PROCESSING => 1,
        self::STATUS_SHIPPED => 2,
        self::STATUS_COMPLETED => 3,
    ];

    /**
     * Kitchen queue. A restaurant never uses the shipping states, so its
     * progress is tracked separately from processing/shipped.
     */
    public const RESTAURANT_FLOW = [
        self::STATUS_PENDING => 0,
        self::STATUS_ACCEPTED => 1,
        self::STATUS_PREPARING => 2,
        self::STATUS_READY => 3,
        self::STATUS_COMPLETED => 4,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'vendor_id',
        'status',
        'carrier',
        'tracking_number',
        'note',
        'shipped_at',
        'completed_at',
        'accepted_at',
        'preparing_at',
        'ready_at',
        'rejected_at',
        'rejection_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'accepted_at' => 'datetime',
            'preparing_at' => 'datetime',
            'ready_at' => 'datetime',
            'rejected_at' => 'datetime',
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

    public function canMoveTo(string $status): bool
    {
        if ($this->status === self::STATUS_CANCELLED || $this->status === self::STATUS_COMPLETED) {
            return false;
        }

        return (self::FLOW[$status] ?? -1) > (self::FLOW[$this->status] ?? -1);
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function canMoveRestaurantTo(string $status): bool
    {
        if (in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED, self::STATUS_REJECTED], true)) {
            return false;
        }

        if ($status === self::STATUS_REJECTED) {
            return (self::RESTAURANT_FLOW[$this->status] ?? -1) < self::RESTAURANT_FLOW[self::STATUS_READY];
        }

        return (self::RESTAURANT_FLOW[$status] ?? -1) > (self::RESTAURANT_FLOW[$this->status] ?? -1);
    }
}
