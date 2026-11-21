<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HireServiceRequest extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_EN_ROUTE = 'en_route';

    public const STATUS_ARRIVED = 'arrived';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_WORK_COMPLETED = 'work_completed';

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_PAYMENT_PENDING = 'payment_pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ASSIGNED,
        self::STATUS_EN_ROUTE,
        self::STATUS_ARRIVED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_WORK_COMPLETED,
        self::STATUS_AWAITING_PAYMENT,
        self::STATUS_PAYMENT_PENDING,
        self::STATUS_COMPLETED,
        self::STATUS_DISPUTED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const JOB_TYPE_ONE_OFF = 'one_off';

    public const JOB_TYPE_RECURRING = 'recurring_session';

    public const JOB_TYPE_HOURLY = 'hourly';

    public const JOB_TYPES = [
        self::JOB_TYPE_ONE_OFF,
        self::JOB_TYPE_RECURRING,
        self::JOB_TYPE_HOURLY,
    ];

    public const PAYMENT_TIMING_ESCROW = 'escrow';

    public const PAYMENT_TIMING_POSTPAID = 'postpaid';

    public const PAYMENT_TIMINGS = [
        self::PAYMENT_TIMING_ESCROW,
        self::PAYMENT_TIMING_POSTPAID,
    ];

    public const BUDGET_FIXED = 'fixed';

    public const BUDGET_HOURLY = 'hourly';

    public const BUDGET_TYPES = [self::BUDGET_FIXED, self::BUDGET_HOURLY];

    public const URGENCY_FLEXIBLE = 'flexible';

    public const URGENCY_TODAY = 'today';

    public const URGENCY_URGENT = 'urgent';

    public const URGENCIES = [self::URGENCY_FLEXIBLE, self::URGENCY_TODAY, self::URGENCY_URGENT];

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_HELD = 'held';

    public const PAYMENT_PARTIAL = 'partial';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    public const PAYMENT_STATUSES = [
        self::PAYMENT_UNPAID,
        self::PAYMENT_HELD,
        self::PAYMENT_PARTIAL,
        self::PAYMENT_PAID,
        self::PAYMENT_REFUNDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'customer_id',
        'professional_id',
        'team_id',
        'hire_profile_id',
        'accepted_bid_id',
        'profession',
        'title',
        'description',
        'budget_type',
        'budget_min',
        'budget_max',
        'currency',
        'urgency',
        'scheduled_at',
        'address',
        'latitude',
        'longitude',
        'status',
        'bidding_closes_at',
        'payment_status',
        'payment_timing',
        'job_type',
        'posting_fee',
        'posting_fee_payment_id',
        'posting_fee_refunded_at',
        'accepted_offer_id',
        'conversation_id',
        'active_session_id',
        'agreed_at',
        'locked_at',
        'sessions_total',
        'sessions_settled',
        'rating_due',
        'expires_at',
        'agreed_terms',
        'last_activity_at',
        'agreed_amount',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'posting_fee' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'scheduled_at' => 'datetime',
            'bidding_closes_at' => 'datetime',
            'posting_fee_refunded_at' => 'datetime',
            'agreed_at' => 'datetime',
            'locked_at' => 'datetime',
            'sessions_total' => 'integer',
            'sessions_settled' => 'integer',
            'rating_due' => 'boolean',
            'expires_at' => 'datetime',
            'agreed_terms' => 'array',
            'last_activity_at' => 'datetime',
            'agreed_amount' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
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

    public function profile(): BelongsTo
    {
        return $this->belongsTo(HireProfile::class, 'hire_profile_id');
    }

    public function professionDefinition(): BelongsTo
    {
        return $this->belongsTo(HireProfession::class, 'profession', 'code');
    }

    public function bids(): HasMany
    {
        return $this->hasMany(HireBid::class, 'service_request_id');
    }

    public function acceptedBid(): BelongsTo
    {
        return $this->belongsTo(HireBid::class, 'accepted_bid_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(HireRequestEvent::class, 'service_request_id')->orderBy('id');
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(HireInvoice::class, 'service_request_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(HireInvoice::class, 'service_request_id')->orderBy('sequence');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(HireOffer::class, 'request_id')->orderByDesc('id');
    }

    public function acceptedOffer(): BelongsTo
    {
        return $this->belongsTo(HireOffer::class, 'accepted_offer_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(HireJobSession::class, 'request_id')->orderBy('sequence');
    }

    public function activeSession(): BelongsTo
    {
        return $this->belongsTo(HireJobSession::class, 'active_session_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function postingFeePayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'posting_fee_payment_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(HireReview::class, 'service_request_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(HireReview::class, 'service_request_id');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isPostpaid(): bool
    {
        return $this->payment_timing !== self::PAYMENT_TIMING_ESCROW;
    }

    public function isEscrow(): bool
    {
        return $this->payment_timing === self::PAYMENT_TIMING_ESCROW;
    }

    public function isLocked(): bool
    {
        return $this->accepted_offer_id !== null;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_ASSIGNED,
            self::STATUS_EN_ROUTE,
            self::STATUS_ARRIVED,
            self::STATUS_IN_PROGRESS,
        ], true);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->customer_id === $user->id;
    }

    public function isAssignedTo(User $user): bool
    {
        return $this->professional_id !== null && $this->professional_id === $user->id;
    }

    public function isParticipant(User $user): bool
    {
        return $this->isOwnedBy($user) || $this->isAssignedTo($user);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN)
            ->where(fn (Builder $query) => $query
                ->whereNull('bidding_closes_at')
                ->orWhere('bidding_closes_at', '>=', now()));
    }
}
