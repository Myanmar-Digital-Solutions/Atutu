<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TaxiDriver extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SUSPENDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'status',
        'online',
        'vehicle_type_id',
        'vehicle_make',
        'vehicle_model',
        'vehicle_color',
        'vehicle_year',
        'plate_number',
        'license_number',
        'license_expiry',
        'nrc_number',
        'service_area',
        'current_lat',
        'current_lng',
        'heading',
        'accuracy',
        'destination_lat',
        'destination_lng',
        'destination_address',
        'destination_expires_at',
        'location_updated_at',
        'last_online_at',
        'rating_avg',
        'ratings_count',
        'completed_rides',
        'cancelled_rides',
        'approved_at',
        'rejected_at',
        'suspended_at',
        'rejection_reason',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'online' => 'boolean',
            'vehicle_year' => 'integer',
            'license_expiry' => 'date',
            'current_lat' => 'float',
            'current_lng' => 'float',
            'heading' => 'float',
            'accuracy' => 'float',
            'destination_lat' => 'float',
            'destination_lng' => 'float',
            'destination_expires_at' => 'datetime',
            'location_updated_at' => 'datetime',
            'last_online_at' => 'datetime',
            'rating_avg' => 'float',
            'ratings_count' => 'integer',
            'completed_rides' => 'integer',
            'cancelled_rides' => 'integer',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'suspended_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(TaxiVehicleType::class);
    }

    public function rides(): HasMany
    {
        return $this->hasMany(TaxiRide::class, 'driver_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(TaxiRideOffer::class, 'driver_id');
    }

    public function activeRide(): HasOne
    {
        return $this->hasOne(TaxiRide::class, 'driver_id')
            ->whereIn('status', TaxiRide::ACTIVE_STATUSES);
    }

    public function scopeApproved(Builder $query): void
    {
        $query->where('status', self::STATUS_APPROVED);
    }

    public function scopeDispatchable(Builder $query): void
    {
        $query->where('status', self::STATUS_APPROVED)
            ->where('online', true)
            ->whereNotNull('current_lat')
            ->whereNotNull('current_lng');
    }

    /**
     * Only treat a driver as present when their app is still sending location.
     */
    public function scopeRecentlyLocated(Builder $query, ?int $minutes = null): void
    {
        $minutes = max(1, $minutes ?? (int) config('atutu.taxi.driver_location_ttl_minutes', 10));

        $query->whereNotNull('location_updated_at')
            ->where('location_updated_at', '>=', now()->subMinutes($minutes));
    }

    public function isRecentlyLocated(?int $minutes = null): bool
    {
        if ($this->location_updated_at === null) {
            return false;
        }

        $minutes = max(1, $minutes ?? (int) config('atutu.taxi.driver_location_ttl_minutes', 10));

        return $this->location_updated_at->gte(now()->subMinutes($minutes));
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isOnline(): bool
    {
        return $this->isApproved() && $this->online;
    }

    public function hasLocation(): bool
    {
        return $this->current_lat !== null && $this->current_lng !== null;
    }

    public function hasActiveDestination(): bool
    {
        return $this->destination_lat !== null
            && $this->destination_lng !== null
            && ($this->destination_expires_at === null || $this->destination_expires_at->isFuture());
    }

    /**
     * @return array{latitude: float, longitude: float, address: string|null, expires_at: string|null}|null
     */
    public function destination(): ?array
    {
        if (! $this->hasActiveDestination()) {
            return null;
        }

        return [
            'latitude' => (float) $this->destination_lat,
            'longitude' => (float) $this->destination_lng,
            'address' => $this->destination_address,
            'expires_at' => optional($this->destination_expires_at)->toIso8601String(),
        ];
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    public function coordinates(): ?array
    {
        if (! $this->hasLocation()) {
            return null;
        }

        return [
            'latitude' => (float) $this->current_lat,
            'longitude' => (float) $this->current_lng,
        ];
    }
}
