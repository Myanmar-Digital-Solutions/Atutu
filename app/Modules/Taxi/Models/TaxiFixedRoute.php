<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Taxi\Services\TaxiPricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiFixedRoute extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'vehicle_type_id',
        'pickup_lat',
        'pickup_lng',
        'pickup_address',
        'pickup_radius_m',
        'dropoff_lat',
        'dropoff_lng',
        'dropoff_address',
        'dropoff_radius_m',
        'fare',
        'currency',
        'bidirectional',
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
            'pickup_lat' => 'float',
            'pickup_lng' => 'float',
            'pickup_radius_m' => 'integer',
            'dropoff_lat' => 'float',
            'dropoff_lng' => 'float',
            'dropoff_radius_m' => 'integer',
            'fare' => 'integer',
            'bidirectional' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(TaxiVehicleType::class, 'vehicle_type_id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function matchesPickup(float $lat, float $lng): bool
    {
        return $this->withinRadius(
            $lat,
            $lng,
            (float) $this->pickup_lat,
            (float) $this->pickup_lng,
            (int) $this->pickup_radius_m,
        );
    }

    public function matchesDropoff(float $lat, float $lng): bool
    {
        return $this->withinRadius(
            $lat,
            $lng,
            (float) $this->dropoff_lat,
            (float) $this->dropoff_lng,
            (int) $this->dropoff_radius_m,
        );
    }

    public function matches(float $pickupLat, float $pickupLng, float $dropoffLat, float $dropoffLng): bool
    {
        if ($this->matchesPickup($pickupLat, $pickupLng) && $this->matchesDropoff($dropoffLat, $dropoffLng)) {
            return true;
        }

        return (bool) $this->bidirectional
            && $this->matchesPickup($dropoffLat, $dropoffLng)
            && $this->matchesDropoff($pickupLat, $pickupLng);
    }

    public function supportsVehicleType(?int $vehicleTypeId): bool
    {
        return $this->vehicle_type_id === null || (int) $this->vehicle_type_id === $vehicleTypeId;
    }

    private function withinRadius(float $lat, float $lng, float $targetLat, float $targetLng, int $radiusMeters): bool
    {
        $km = app(TaxiPricingService::class)->distanceKm($lat, $lng, $targetLat, $targetLng);

        return $km * 1000 <= max(50, $radiusMeters);
    }
}
