<?php

namespace App\Modules\Taxi\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaxiVehicleType extends Model
{
    public const MODE_METERED = 'metered';

    public const MODE_FIXED = 'fixed';

    public const MODE_KILOMETRE = 'kilometre';

    public const MODE_NEGOTIATED = 'negotiated';

    public const MODE_ROUTE = 'route';

    public const FARE_MODES = [
        self::MODE_METERED,
        self::MODE_FIXED,
        self::MODE_KILOMETRE,
        self::MODE_NEGOTIATED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'description',
        'icon',
        'capacity',
        'base_fare',
        'per_km_fare',
        'kilometre_fare',
        'per_minute_fare',
        'minimum_fare',
        'cancellation_fee',
        'waiting_per_minute',
        'luggage_fee',
        'night_surcharge_bps',
        'peak_surcharge_bps',
        'long_distance_after_km',
        'long_distance_per_km_fare',
        'max_fare',
        'fare_modes',
        'default_fare_mode',
        'platform_fee_bps',
        'currency',
        'is_active',
        'sort_order',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'base_fare' => 'integer',
            'per_km_fare' => 'integer',
            'kilometre_fare' => 'integer',
            'per_minute_fare' => 'integer',
            'minimum_fare' => 'integer',
            'cancellation_fee' => 'integer',
            'waiting_per_minute' => 'integer',
            'luggage_fee' => 'integer',
            'night_surcharge_bps' => 'integer',
            'peak_surcharge_bps' => 'integer',
            'long_distance_after_km' => 'float',
            'long_distance_per_km_fare' => 'integer',
            'max_fare' => 'integer',
            'fare_modes' => 'array',
            'platform_fee_bps' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return list<string>
     */
    public function fareModes(): array
    {
        $modes = is_array($this->fare_modes) ? $this->fare_modes : [];
        $modes = array_values(array_intersect(self::FARE_MODES, $modes));

        return $modes === [] ? [self::MODE_METERED] : $modes;
    }

    public function supportsFareMode(string $mode): bool
    {
        return in_array($mode, $this->fareModes(), true);
    }

    public function defaultFareMode(): string
    {
        $mode = (string) ($this->default_fare_mode ?: self::MODE_METERED);

        return $this->supportsFareMode($mode) ? $mode : $this->fareModes()[0];
    }

    public function nightSurchargeBps(): int
    {
        return (int) ($this->night_surcharge_bps
            ?? config('atutu.taxi.night.surcharge_bps', 0));
    }

    public function peakSurchargeBps(): int
    {
        return (int) ($this->peak_surcharge_bps
            ?? config('atutu.taxi.peak.surcharge_bps', 0));
    }

    public function maxFare(): int
    {
        return max(0, (int) $this->max_fare);
    }

    /**
     * Flat per-km rate used by the kilometre fare mode.
     */
    public function kilometreFare(): int
    {
        return (int) ($this->kilometre_fare ?? $this->per_km_fare);
    }

    public function hasDistanceTier(): bool
    {
        return (float) $this->long_distance_after_km > 0
            && (int) $this->long_distance_per_km_fare > 0;
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function drivers(): HasMany
    {
        return $this->hasMany(TaxiDriver::class, 'vehicle_type_id');
    }

    public function rides(): HasMany
    {
        return $this->hasMany(TaxiRide::class, 'vehicle_type_id');
    }

    public function platformFeeBps(): int
    {
        return (int) ($this->platform_fee_bps
            ?? config('atutu.taxi.platform_fee_bps', 1500));
    }
}
