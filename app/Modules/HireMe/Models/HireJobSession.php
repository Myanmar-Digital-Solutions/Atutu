<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class HireJobSession extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_WORK_COMPLETED = 'work_completed';

    public const STATUS_REWORK_REQUESTED = 'rework_requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PAYMENT_PENDING = 'payment_pending';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_MISSED = 'missed';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_WORK_COMPLETED,
        self::STATUS_REWORK_REQUESTED,
        self::STATUS_APPROVED,
        self::STATUS_PAYMENT_PENDING,
        self::STATUS_SETTLED,
        self::STATUS_CANCELLED,
        self::STATUS_MISSED,
    ];

    /**
     * Statuses after which a session can never be billed again.
     *
     * @var list<string>
     */
    public const TERMINAL_STATUSES = [
        self::STATUS_SETTLED,
        self::STATUS_CANCELLED,
        self::STATUS_MISSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'request_id',
        'offer_id',
        'professional_id',
        'sequence',
        'status',
        'scheduled_start_at',
        'scheduled_end_at',
        'duration_minutes',
        'started_at',
        'work_completed_at',
        'approved_at',
        'settled_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'hours_worked',
        'amount',
        'currency',
        'professional_notes',
        'evidence',
        'rework_count',
        'rework_reason',
        'last_rework_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'duration_minutes' => 'integer',
            'started_at' => 'datetime',
            'work_completed_at' => 'datetime',
            'approved_at' => 'datetime',
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'hours_worked' => 'float',
            'amount' => 'integer',
            'evidence' => 'array',
            'rework_count' => 'integer',
            'last_rework_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class, 'request_id');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(HireOffer::class, 'offer_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(
            HireInvoice::class,
            'hire_invoice_sessions',
            'session_id',
            'invoice_id',
        )->withPivot('amount');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_SETTLED;
    }

    public function scopeBillable(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::TERMINAL_STATUSES);
    }
}
