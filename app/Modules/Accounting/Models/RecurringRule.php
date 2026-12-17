<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The calendar half of recurring billing.
 *
 * Only `next_run_on` decides when something is due, and a run always moves it
 * forward before anything else can fail — a rule that errors is a rule that
 * stays stuck, and a stuck rule bills twice the day it is fixed.
 */
class RecurringRule extends Model
{
    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_YEARLY = 'yearly';

    public const FREQUENCIES = [
        self::FREQUENCY_DAILY,
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
        self::FREQUENCY_YEARLY,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_FINISHED = 'finished';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAUSED, self::STATUS_FINISHED];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_recurring_rules';

    protected $fillable = [
        'workspace_id',
        'document_id',
        'name',
        'frequency',
        'interval',
        'start_on',
        'next_run_on',
        'end_on',
        'occurrences_limit',
        'occurrences_run',
        'auto_issue',
        'status',
        'last_run_on',
        'last_document_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_on' => 'date',
            'next_run_on' => 'date',
            'end_on' => 'date',
            'auto_issue' => 'boolean',
            'interval' => 'integer',
            'occurrences_limit' => 'integer',
            'occurrences_run' => 'integer',
            'last_run_on' => 'date',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function lastDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'last_document_id');
    }

    /**
     * The date after `$from` this rule would next run on.
     *
     * A month that has no such day bills on its last day — a rent rule set on
     * the 31st must not silently skip June — and every other frequency steps the
     * obvious number of days.
     */
    public function nextDateAfter(CarbonInterface $from): Carbon
    {
        $interval = max(1, (int) $this->interval);
        $base = $from->copy()->startOfDay();
        $anchorDay = (int) ($this->start_on?->day ?? $base->day);

        return match ((string) $this->frequency) {
            self::FREQUENCY_DAILY => $base->addDays($interval),
            self::FREQUENCY_WEEKLY => $base->addWeeks($interval),
            self::FREQUENCY_YEARLY => $base->addYears($interval),
            default => $this->nextMonth($base, $interval, $anchorDay),
        };
    }

    private function nextMonth(Carbon $base, int $interval, int $anchorDay): Carbon
    {
        $month = $base->copy()->startOfMonth()->addMonths($interval);
        $lastDay = (int) $month->daysInMonth;

        return $month->day(min(max(1, $anchorDay), $lastDay));
    }
}
