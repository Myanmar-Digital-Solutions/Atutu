<?php

namespace App\Modules\Simulation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A job held by one simulated citizen, paid out of another simulated citizen's
 * wallet.
 *
 * Salary is deliberately not minted. The employer keeps a payroll float and the
 * transfer is an ordinary ledger movement, so a town of citizens can only ever
 * circulate the money it was seeded with.
 */
class SimEmployment extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const PAY_WEEKLY = 'weekly';

    public const PAY_MONTHLY = 'monthly';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employer_citizen_id',
        'citizen_id',
        'job_title',
        'profession',
        'salary',
        'currency',
        'pay_cycle',
        'work_days',
        'shift_start',
        'shift_end',
        'work_burn',
        'last_paid_at',
        'started_at',
        'ended_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'work_days' => 'array',
            'salary' => 'integer',
            'work_burn' => 'integer',
            'last_paid_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(SimCitizen::class, 'employer_citizen_id');
    }

    public function citizen(): BelongsTo
    {
        return $this->belongsTo(SimCitizen::class, 'citizen_id');
    }

    public function worksOn(int $weekday): bool
    {
        return in_array($weekday, array_map('intval', (array) $this->work_days), true);
    }

    /**
     * @return array{0: int, 1: int} start and end hour in 24h local time
     */
    public function shiftHours(): array
    {
        return [
            (int) substr((string) $this->shift_start, 0, 2),
            (int) substr((string) $this->shift_end, 0, 2),
        ];
    }

    /**
     * Whether the clock sits inside this job's shift window.
     */
    public function isWithinShift(Carbon $at): bool
    {
        [$from, $to] = $this->shiftHours();
        $minute = ((int) $at->format('G') * 60) + (int) $at->format('i');

        return $minute >= $from * 60 && $minute < ($to <= $from ? 1440 : $to * 60);
    }

    /**
     * What one day of this job is worth.
     *
     * A shift pays as it is worked rather than on a payroll cycle the town may never
     * reach: 22 is the working days a Myanmar month leaves after weekends, and it
     * keeps the monthly salary figure the persona was seeded with intact.
     */
    public function dailyWage(): int
    {
        return max(0, intdiv(max(0, (int) $this->salary), 22));
    }

    public function workedOn(Carbon $clock): bool
    {
        return $this->last_paid_at !== null && $this->last_paid_at->toDateString() === $clock->toDateString();
    }
}
