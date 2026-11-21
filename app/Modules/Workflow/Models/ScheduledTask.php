<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledTask extends Model
{
    use BelongsToWorkspace;

    public const FREQUENCY_HOURLY = 'hourly';

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_CRON = 'cron';

    public const FREQUENCIES = [
        self::FREQUENCY_HOURLY, self::FREQUENCY_DAILY,
        self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY, self::FREQUENCY_CRON,
    ];

    protected $table = 'scheduled_tasks';

    protected $fillable = [
        'app',
        'name',
        'frequency',
        'cron_expression',
        'command',
        'payload',
        'timezone',
        'next_run_at',
        'last_run_at',
        'last_status',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', now());
    }
}
