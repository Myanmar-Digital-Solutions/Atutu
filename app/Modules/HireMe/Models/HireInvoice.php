<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HireInvoice extends Model
{
    public const STATUS_ISSUED = 'issued';

    public const STATUS_PAYMENT_SENT = 'payment_sent';

    public const STATUS_PAID = 'paid';

    public const STATUS_OVERDUE = 'overdue';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_VOID = 'void';

    public const STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_PAYMENT_SENT,
        self::STATUS_PAID,
        self::STATUS_OVERDUE,
        self::STATUS_DISPUTED,
        self::STATUS_VOID,
    ];

    public const COMMISSION_PENDING = 'pending';

    public const COMMISSION_COLLECTED = 'collected';

    public const COMMISSION_WAIVED = 'waived';

    public const COMMISSION_STATUSES = [
        self::COMMISSION_PENDING,
        self::COMMISSION_COLLECTED,
        self::COMMISSION_WAIVED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'service_request_id',
        'sequence',
        'customer_id',
        'professional_id',
        'team_id',
        'payment_id',
        'job_type',
        'settlement_plan',
        'currency',
        'items',
        'subtotal',
        'platform_fee',
        'total',
        'professional_payout',
        'commission_bps',
        'commission_status',
        'commission_collected_at',
        'payment_channel',
        'customer_sent_at',
        'professional_received_at',
        'period_start',
        'period_end',
        'due_at',
        'disputed_at',
        'voided_at',
        'void_reason',
        'status',
        'issued_at',
        'paid_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'items' => 'array',
            'subtotal' => 'integer',
            'platform_fee' => 'integer',
            'total' => 'integer',
            'professional_payout' => 'integer',
            'commission_bps' => 'integer',
            'commission_collected_at' => 'datetime',
            'customer_sent_at' => 'datetime',
            'professional_received_at' => 'datetime',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'due_at' => 'datetime',
            'disputed_at' => 'datetime',
            'voided_at' => 'datetime',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(
            HireJobSession::class,
            'hire_invoice_sessions',
            'invoice_id',
            'session_id',
        )->withPivot('amount');
    }

    public function review(): HasOne
    {
        return $this->hasOne(HireReview::class, 'invoice_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isVoid(): bool
    {
        return $this->status === self::STATUS_VOID;
    }

    public function isPayable(): bool
    {
        return in_array($this->status, [self::STATUS_ISSUED, self::STATUS_OVERDUE], true);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_ISSUED,
            self::STATUS_PAYMENT_SENT,
            self::STATUS_OVERDUE,
        ]);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('status', self::STATUS_OVERDUE)
                ->orWhere(function (Builder $query): void {
                    $query->whereIn('status', [
                        self::STATUS_ISSUED,
                        self::STATUS_PAYMENT_SENT,
                    ])
                        ->whereNotNull('due_at')
                        ->where('due_at', '<', now());
                });
        });
    }

    public function scopeCommissionPending(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_VOID)
            ->where('commission_status', self::COMMISSION_PENDING);
    }
}
