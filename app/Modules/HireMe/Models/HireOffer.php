<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HireOffer extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_SUPERSEDED,
        self::STATUS_EXPIRED,
    ];

    public const OFFERED_BY_CUSTOMER = 'customer';

    public const OFFERED_BY_PROFESSIONAL = 'professional';

    public const OFFERED_BY = [
        self::OFFERED_BY_CUSTOMER,
        self::OFFERED_BY_PROFESSIONAL,
    ];

    public const SETTLEMENT_PER_SESSION = 'per_session';

    public const SETTLEMENT_MILESTONE = 'milestone';

    public const SETTLEMENT_PLANS = [
        self::SETTLEMENT_PER_SESSION,
        self::SETTLEMENT_MILESTONE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'request_id',
        'conversation_id',
        'message_id',
        'created_by',
        'offered_by',
        'professional_id',
        'hire_profile_id',
        'job_type',
        'currency',
        'price',
        'total_amount',
        'sessions_count',
        'session_duration_minutes',
        'estimated_hours',
        'max_hours',
        'recurrence',
        'scheduled_start_at',
        'scheduled_end_at',
        'settlement_plan',
        'milestone_size',
        'cancellation_hours',
        'terms',
        'status',
        'supersedes_offer_id',
        'expires_at',
        'accepted_at',
        'accepted_by',
        'rejected_at',
        'rejection_reason',
        'withdrawn_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'total_amount' => 'integer',
            'sessions_count' => 'integer',
            'session_duration_minutes' => 'integer',
            'estimated_hours' => 'float',
            'max_hours' => 'float',
            'recurrence' => 'array',
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'milestone_size' => 'integer',
            'cancellation_hours' => 'integer',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class, 'request_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(HireProfile::class, 'hire_profile_id');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_offer_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(HireJobSession::class, 'offer_id')->orderBy('sequence');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActionable(): bool
    {
        return $this->isPending() && ! $this->isExpired();
    }

    public function receiverId(): ?int
    {
        if ($this->offered_by === self::OFFERED_BY_CUSTOMER) {
            return $this->professional_id;
        }

        return $this->request?->customer_id;
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeActionable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    public function scopeExpiringSoon(Builder $query, int $minutes = 60): Builder
    {
        return $query->where('status', self::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now(), now()->addMinutes(max(1, $minutes))]);
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('status', self::STATUS_EXPIRED)
                ->orWhere(function (Builder $query): void {
                    $query->where('status', self::STATUS_PENDING)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', now());
                });
        });
    }
}
