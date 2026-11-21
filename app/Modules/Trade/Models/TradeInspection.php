<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeInspection extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_SCHEDULED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PASSED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    public const RESULT_PASS = 'pass';

    public const RESULT_FAIL = 'fail';

    public const RESULT_CONDITIONAL = 'conditional';

    public const RESULTS = [self::RESULT_PASS, self::RESULT_FAIL, self::RESULT_CONDITIONAL];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'order_id',
        'provider_id',
        'requested_by',
        'scope',
        'status',
        'result',
        'fee',
        'currency',
        'currency_exponent',
        'scheduled_at',
        'started_at',
        'completed_at',
        'report_document_id',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fee' => 'integer',
            'currency_exponent' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(TradeInspectionProvider::class, 'provider_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reportDocument(): BelongsTo
    {
        return $this->belongsTo(TradeDocument::class, 'report_document_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_REQUESTED,
            self::STATUS_SCHEDULED,
            self::STATUS_IN_PROGRESS,
        ]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_REQUESTED,
            self::STATUS_SCHEDULED,
            self::STATUS_IN_PROGRESS,
        ], true);
    }
}
