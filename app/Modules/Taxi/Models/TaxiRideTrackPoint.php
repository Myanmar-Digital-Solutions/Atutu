<?php

namespace App\Modules\Taxi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiRideTrackPoint extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'ride_id',
        'driver_id',
        'sequence',
        'latitude',
        'longitude',
        'heading',
        'speed_kph',
        'accuracy',
        'segment_km',
        'cumulative_km',
        'recorded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'heading' => 'float',
            'speed_kph' => 'float',
            'accuracy' => 'float',
            'segment_km' => 'float',
            'cumulative_km' => 'float',
            'recorded_at' => 'datetime',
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
}
