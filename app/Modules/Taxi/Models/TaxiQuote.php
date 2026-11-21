<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiQuote extends Model
{
    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_WALLET = 'wallet';

    public const PAYMENT_KPAY = 'kpay';

    public const PAYMENT_WAVEPAY = 'wavepay';

    public const PAYMENT_CBPAY = 'cbpay';

    public const PAYMENT_METHODS = [
        self::PAYMENT_CASH,
        self::PAYMENT_WALLET,
        self::PAYMENT_KPAY,
        self::PAYMENT_WAVEPAY,
        self::PAYMENT_CBPAY,
    ];

    /**
     * Mobile money is collected by the driver (like cash) and settled by
     * deducting the platform commission from the driver's wallet.
     */
    public const DIRECT_PAYMENT_METHODS = [
        self::PAYMENT_CASH,
        self::PAYMENT_KPAY,
        self::PAYMENT_WAVEPAY,
        self::PAYMENT_CBPAY,
    ];

    public static function isDirectPayment(string $method): bool
    {
        return in_array($method, self::DIRECT_PAYMENT_METHODS, true);
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'token',
        'user_id',
        'vehicle_type_id',
        'pickup_lat',
        'pickup_lng',
        'pickup_address',
        'dropoff_lat',
        'dropoff_lng',
        'dropoff_address',
        'distance_km',
        'duration_minutes',
        'surge_multiplier',
        'base_fare',
        'distance_fare',
        'time_fare',
        'minimum_adjustment',
        'total_fare',
        'fare_mode',
        'fixed_route_id',
        'stops',
        'scheduled_at',
        'has_luggage',
        'promotion_id',
        'promotion_code',
        'discount_amount',
        'preferences',
        'pickup_note',
        'offered_fare',
        'night_surcharge',
        'peak_surcharge',
        'weather_surcharge',
        'luggage_fee',
        'fare_min',
        'fare_max',
        'currency',
        'payment_method',
        'expires_at',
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
            'surge_multiplier' => 'float',
            'base_fare' => 'integer',
            'distance_fare' => 'integer',
            'time_fare' => 'integer',
            'minimum_adjustment' => 'integer',
            'total_fare' => 'integer',
            'stops' => 'array',
            'scheduled_at' => 'datetime',
            'has_luggage' => 'boolean',
            'discount_amount' => 'integer',
            'preferences' => 'array',
            'offered_fare' => 'integer',
            'night_surcharge' => 'integer',
            'peak_surcharge' => 'integer',
            'weather_surcharge' => 'integer',
            'luggage_fee' => 'integer',
            'fare_min' => 'integer',
            'fare_max' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function fareMode(): string
    {
        return (string) ($this->fare_mode ?: TaxiVehicleType::MODE_METERED);
    }

    public function isNegotiated(): bool
    {
        return $this->fareMode() === TaxiVehicleType::MODE_NEGOTIATED;
    }

    /**
     * @return list<array{latitude: float, longitude: float, address: string}>
     */
    public function stopPoints(): array
    {
        return array_values(array_map(fn (array $stop) => [
            'latitude' => (float) $stop['latitude'],
            'longitude' => (float) $stop['longitude'],
            'address' => (string) $stop['address'],
        ], is_array($this->stops) ? $this->stops : []));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(TaxiVehicleType::class, 'vehicle_type_id');
    }

    public function fixedRoute(): BelongsTo
    {
        return $this->belongsTo(TaxiFixedRoute::class, 'fixed_route_id');
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(TaxiPromotion::class, 'promotion_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
