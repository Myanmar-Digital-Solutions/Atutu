<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaxiRide extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SEARCHING = 'searching';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_ARRIVED = 'arrived';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_SEARCHING,
        self::STATUS_ASSIGNED,
        self::STATUS_ARRIVED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    public const ACTIVE_STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_SEARCHING,
        self::STATUS_ASSIGNED,
        self::STATUS_ARRIVED,
        self::STATUS_IN_PROGRESS,
    ];

    public const CANCELLED_BY_RIDER = 'rider';

    public const CANCELLED_BY_DRIVER = 'driver';

    public const CANCELLED_BY_SYSTEM = 'system';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'rider_id',
        'driver_id',
        'vehicle_type_id',
        'quote_id',
        'status',
        'payment_method',
        'pickup_lat',
        'pickup_lng',
        'pickup_address',
        'dropoff_lat',
        'dropoff_lng',
        'dropoff_address',
        'distance_km',
        'duration_minutes',
        'actual_distance_km',
        'actual_duration_minutes',
        'fare_basis',
        'fare_mode',
        'fixed_route_id',
        'tracked_points',
        'surge_multiplier',
        'base_fare',
        'distance_fare',
        'time_fare',
        'waiting_fare',
        'night_surcharge',
        'peak_surcharge',
        'weather_surcharge',
        'luggage_fee',
        'toll_fee',
        'parking_fee',
        'surcharge_total',
        'tip_amount',
        'promotion_id',
        'promotion_code',
        'discount_amount',
        'preferences',
        'pickup_note',
        'pickup_pin',
        'pickup_verified_at',
        'share_token',
        'share_expires_at',
        'invoice_token',
        'invoice_shared_by',
        'invoice_shared_at',
        'invoice_expires_at',
        'offered_fare',
        'agreed_fare',
        'fare_min',
        'fare_max',
        'scheduled_at',
        'scheduled_dispatch_at',
        'payment_reference',
        'payment_confirmed_at',
        'estimated_fare',
        'final_fare',
        'platform_fee',
        'driver_earnings',
        'cancellation_fee',
        'currency',
        'notes',
        'search_expires_at',
        'assigned_at',
        'arrived_at',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'rider_rating',
        'driver_rating',
        'rider_review',
        'driver_review',
        'rider_rated_at',
        'driver_rated_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pickup_lat' => 'float',
            'pickup_lng' => 'float',
            'dropoff_lat' => 'float',
            'dropoff_lng' => 'float',
            'distance_km' => 'float',
            'duration_minutes' => 'integer',
            'actual_distance_km' => 'float',
            'actual_duration_minutes' => 'integer',
            'tracked_points' => 'integer',
            'surge_multiplier' => 'float',
            'base_fare' => 'integer',
            'distance_fare' => 'integer',
            'time_fare' => 'integer',
            'waiting_fare' => 'integer',
            'night_surcharge' => 'integer',
            'peak_surcharge' => 'integer',
            'weather_surcharge' => 'integer',
            'luggage_fee' => 'integer',
            'toll_fee' => 'integer',
            'parking_fee' => 'integer',
            'surcharge_total' => 'integer',
            'tip_amount' => 'integer',
            'discount_amount' => 'integer',
            'preferences' => 'array',
            'pickup_verified_at' => 'datetime',
            'share_expires_at' => 'datetime',
            'invoice_shared_at' => 'datetime',
            'invoice_expires_at' => 'datetime',
            'offered_fare' => 'integer',
            'agreed_fare' => 'integer',
            'fare_min' => 'integer',
            'fare_max' => 'integer',
            'scheduled_at' => 'datetime',
            'scheduled_dispatch_at' => 'datetime',
            'payment_confirmed_at' => 'datetime',
            'estimated_fare' => 'integer',
            'final_fare' => 'integer',
            'platform_fee' => 'integer',
            'driver_earnings' => 'integer',
            'cancellation_fee' => 'integer',
            'search_expires_at' => 'datetime',
            'assigned_at' => 'datetime',
            'arrived_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'rider_rating' => 'integer',
            'driver_rating' => 'integer',
            'rider_rated_at' => 'datetime',
            'driver_rated_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(TaxiDriver::class, 'driver_id');
    }

    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(TaxiVehicleType::class, 'vehicle_type_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TaxiQuote::class, 'quote_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(TaxiRideOffer::class, 'ride_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TaxiRideEvent::class, 'ride_id');
    }

    public function trackPoints(): HasMany
    {
        return $this->hasMany(TaxiRideTrackPoint::class, 'ride_id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(TaxiRideStop::class, 'ride_id')->orderBy('sequence');
    }

    public function counters(): HasMany
    {
        return $this->hasMany(TaxiRideCounter::class, 'ride_id');
    }

    public function fixedRoute(): BelongsTo
    {
        return $this->belongsTo(TaxiFixedRoute::class, 'fixed_route_id');
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(TaxiPromotion::class, 'promotion_id');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(TaxiPromotionRedemption::class, 'ride_id');
    }

    public function safetyEvents(): HasMany
    {
        return $this->hasMany(TaxiSafetyEvent::class, 'ride_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(TaxiRideIssue::class, 'ride_id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function scopeCompleted(Builder $query): void
    {
        $query->where('status', self::STATUS_COMPLETED);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_SCHEDULED;
    }

    public function fareMode(): string
    {
        return (string) ($this->fare_mode ?: TaxiVehicleType::MODE_METERED);
    }

    public function fare(): int
    {
        return (int) ($this->final_fare ?? $this->agreed_fare ?? $this->estimated_fare);
    }

    public function driverShare(): int
    {
        return (int) $this->driver_earnings;
    }

    public function hasPickupPin(): bool
    {
        return $this->pickup_pin !== null && $this->pickup_pin !== '';
    }

    public function isShareActive(): bool
    {
        return $this->share_token !== null
            && ($this->share_expires_at === null || $this->share_expires_at->isFuture());
    }

    public function isInvoiceShareActive(): bool
    {
        return $this->invoice_token !== null
            && ($this->invoice_expires_at === null || $this->invoice_expires_at->isFuture());
    }
}
