<?php

namespace App\Modules\Simulation\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The shared world clock for one market.
 *
 * Citizens do not each carry their own time: a movie, a dinner table and a shift
 * only make sense if everyone reads the same hour. One row per country keeps the
 * whole population on a single clock while still letting `sim:day` leap forward
 * without touching wall-clock time.
 */
class SimWorld extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'country_code',
        'clock_at',
        'day_number',
        'last_tick_at',
        'ticks_run',
    ];

    protected function casts(): array
    {
        return [
            'clock_at' => 'datetime',
            'last_tick_at' => 'datetime',
            'day_number' => 'integer',
            'ticks_run' => 'integer',
        ];
    }

    public static function for(string $countryCode): self
    {
        return static::query()->firstOrCreate(
            ['country_code' => strtoupper($countryCode)],
            ['clock_at' => now(), 'day_number' => 1],
        );
    }
}
