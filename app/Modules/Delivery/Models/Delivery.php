<?php

namespace App\Modules\Delivery\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Delivery extends Model
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_PICKED_UP = 'picked_up';

    public const STATUS_IN_TRANSIT = 'in_transit';

    public const STATUS_OUT_FOR_DELIVERY = 'out_for_delivery';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const EVENT_DELAYED = 'delayed';

    public const EVENT_GEOFENCE = 'geofence';

    public const EVENT_STOP_ARRIVED = 'stop_arrived';

    public const EVENT_STOP_DEPARTED = 'stop_departed';

    /**
     * @var array<string, string>
     */
    public const EVENT_LABELS = [
        self::EVENT_DELAYED => 'Delayed',
        self::EVENT_GEOFENCE => 'Geofence alert',
        self::EVENT_STOP_ARRIVED => 'Stop arrived',
        self::EVENT_STOP_DEPARTED => 'Stop departed',
    ];

    public const RECEIPT_PENDING = 'pending';

    public const RECEIPT_CONFIRMED = 'confirmed';

    public const RECEIPT_DISPUTED = 'disputed';

    public const CONDITION_GOOD = 'good';

    public const CONDITION_DAMAGED = 'damaged';

    public const CONDITION_PARTIAL = 'partial';

    /**
     * @var array<string, string>
     */
    public const RECEIPT_STATUSES = [
        self::RECEIPT_PENDING => 'Awaiting receipt',
        self::RECEIPT_CONFIRMED => 'Goods received',
        self::RECEIPT_DISPUTED => 'Receipt disputed',
    ];

    /**
     * @var array<string, string>
     */
    public const RECEIPT_CONDITIONS = [
        self::CONDITION_GOOD => 'Received in good condition',
        self::CONDITION_DAMAGED => 'Damaged',
        self::CONDITION_PARTIAL => 'Partially received',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        self::STATUS_CONFIRMED => 'Booking confirmed',
        self::STATUS_ASSIGNED => 'Courier assigned',
        self::STATUS_PICKED_UP => 'Picked up',
        self::STATUS_IN_TRANSIT => 'In transit',
        self::STATUS_OUT_FOR_DELIVERY => 'Out for delivery',
        self::STATUS_DELIVERED => 'Delivered',
        self::STATUS_CANCELLED => 'Cancelled',
        self::STATUS_FAILED => 'Delivery failed',
    ];

    /**
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [
        self::STATUS_CONFIRMED,
        self::STATUS_ASSIGNED,
        self::STATUS_PICKED_UP,
        self::STATUS_IN_TRANSIT,
        self::STATUS_OUT_FOR_DELIVERY,
    ];

    /**
     * Statuses that can still receive a driver location ping.
     *
     * @var list<string>
     */
    public const TRACKABLE_STATUSES = [
        self::STATUS_ASSIGNED,
        self::STATUS_PICKED_UP,
        self::STATUS_IN_TRANSIT,
        self::STATUS_OUT_FOR_DELIVERY,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'courier_partner_id',
        'driver_user_id',
        'driver_name',
        'driver_phone',
        'code',
        'courier',
        'courier_name',
        'service',
        'service_label',
        'status',
        'pickup_name',
        'pickup_phone',
        'pickup_address',
        'pickup_lat',
        'pickup_lng',
        'dropoff_name',
        'dropoff_phone',
        'dropoff_address',
        'dropoff_lat',
        'dropoff_lng',
        'parcel_type',
        'size',
        'weight_kg',
        'declared_value',
        'distance_km',
        'fee',
        'currency',
        'payment_method',
        'notes',
        'estimated_delivery_at',
        'accepted_at',
        'picked_up_at',
        'in_transit_at',
        'arrived_at',
        'delayed_at',
        'failed_at',
        'failure_reason',
        'recipient_name',
        'pod_notes',
        'pod_lat',
        'pod_lng',
        'rating',
        'rating_note',
        'rated_at',
        'current_lat',
        'current_lng',
        'location_updated_at',
        'delivered_at',
        'cancelled_at',
        'receipt_status',
        'receipt_condition',
        'received_by',
        'receipt_note',
        'received_at',
        'cod_amount',
        'cod_collected_at',
        'warehouse_slot_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'courier_partner_id' => 'integer',
            'driver_user_id' => 'integer',
            'pickup_lat' => 'float',
            'pickup_lng' => 'float',
            'dropoff_lat' => 'float',
            'dropoff_lng' => 'float',
            'weight_kg' => 'float',
            'distance_km' => 'float',
            'declared_value' => 'integer',
            'fee' => 'integer',
            'estimated_delivery_at' => 'datetime',
            'accepted_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'in_transit_at' => 'datetime',
            'arrived_at' => 'datetime',
            'delayed_at' => 'datetime',
            'failed_at' => 'datetime',
            'pod_lat' => 'float',
            'pod_lng' => 'float',
            'rating' => 'integer',
            'rated_at' => 'datetime',
            'current_lat' => 'float',
            'current_lng' => 'float',
            'location_updated_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'received_at' => 'datetime',
            'cod_amount' => 'integer',
            'cod_collected_at' => 'datetime',
            'warehouse_slot_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id');
    }

    public function courierPartner(): BelongsTo
    {
        return $this->belongsTo(CourierPartner::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeliveryEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(DeliveryProof::class)->orderBy('id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(DeliveryStop::class)->orderBy('position');
    }

    public function warehouseSlot(): BelongsTo
    {
        return $this->belongsTo(WarehouseSlot::class);
    }

    public function trackPoints(): HasMany
    {
        return $this->hasMany(DeliveryTrackPoint::class)->orderBy('recorded_at')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function scopeTrackable(Builder $query): Builder
    {
        return $query->whereIn('status', self::TRACKABLE_STATUSES);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function canCancel(): bool
    {
        return in_array($this->status, [
            self::STATUS_CONFIRMED,
            self::STATUS_ASSIGNED,
        ], true);
    }

    public function canReschedule(): bool
    {
        return $this->isActive();
    }

    public function canRate(): bool
    {
        return $this->status === self::STATUS_DELIVERED && $this->rated_at === null;
    }

    public function canConfirmReceipt(): bool
    {
        return $this->status === self::STATUS_DELIVERED
            && in_array($this->receipt_status, [null, self::RECEIPT_PENDING], true);
    }

    public function hasPendingStops(): bool
    {
        return $this->stops->contains(fn (DeliveryStop $stop) => ! $stop->isDeparted());
    }

    public function receiptStatusLabel(): string
    {
        return self::RECEIPT_STATUSES[$this->receipt_status] ?? ucfirst((string) $this->receipt_status);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
