<?php

namespace App\Modules\Simulation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Bookkeeping for one engine run, whether that is a scheduled tick or a whole
 * simulated day replayed by hand.
 *
 * A run records the simulated window it covered, not the wall-clock one, so two
 * replays of the same clock range can be compared row for row.
 */
class SimRun extends Model
{
    public const MODE_TICK = 'tick';

    public const MODE_DAY = 'day';

    public const MODE_MANUAL = 'manual';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'mode',
        'started_at',
        'finished_at',
        'sim_from',
        'sim_to',
        'ticks',
        'citizens',
        'acted',
        'skipped',
        'failed',
        'earned',
        'spent',
        'stats',
        'note',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'sim_from' => 'datetime',
            'sim_to' => 'datetime',
            'stats' => 'array',
            'ticks' => 'integer',
            'citizens' => 'integer',
            'acted' => 'integer',
            'skipped' => 'integer',
            'failed' => 'integer',
            'earned' => 'integer',
            'spent' => 'integer',
        ];
    }

    public function actions(): HasMany
    {
        return $this->hasMany(SimAction::class, 'run_id');
    }

    public static function begin(string $mode, ?Carbon $simFrom = null): self
    {
        return static::query()->create([
            'mode' => $mode,
            'started_at' => now(),
            'sim_from' => $simFrom,
        ]);
    }
}
