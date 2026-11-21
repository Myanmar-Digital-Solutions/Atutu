<?php

namespace App\Modules\Taxi\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiRideOffer extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ride_id',
        'driver_id',
        'status',
        'distance_km',
        'eta_minutes',
        'expires_at',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'distance_km' => 'float',
            'eta_minutes' => 'integer',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(TaxiRide::class, 'ride_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(TaxiDriver::class, 'driver_id');
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Offers that must not be re-sent to the same driver: the driver either
     * answered them already or is still inside the response window.
     */
    public function scopeBlocking(Builder $query): void
    {
        $query->where(function (Builder $query): void {
            $query->whereIn('status', [
                self::STATUS_ACCEPTED,
                self::STATUS_DECLINED,
                self::STATUS_CANCELLED,
            ])->orWhere(function (Builder $query): void {
                $query->where('status', self::STATUS_PENDING)
                    ->where('expires_at', '>', now());
            });
        });
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
