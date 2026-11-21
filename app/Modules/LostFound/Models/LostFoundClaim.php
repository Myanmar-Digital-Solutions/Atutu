<?php

namespace App\Modules\LostFound\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LostFoundClaim extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_CANCELLED,
        self::STATUS_COMPLETED,
        self::STATUS_DISPUTED,
        self::STATUS_EXPIRED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'post_id',
        'claimant_id',
        'status',
        'message',
        'proof_note',
        'contact_phone',
        'reward_amount',
        'reward_currency',
        'reward_escrowed_at',
        'reward_escrow_transaction_id',
        'reward_released_at',
        'payout_transaction_id',
        'reward_refunded_at',
        'handover_code',
        'rejection_reason',
        'dispute_reason',
        'resolution_note',
        'accepted_at',
        'rejected_at',
        'withdrawn_at',
        'cancelled_at',
        'completed_at',
        'disputed_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reward_amount' => 'integer',
            'reward_escrowed_at' => 'datetime',
            'reward_released_at' => 'datetime',
            'reward_refunded_at' => 'datetime',
            'accepted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'disputed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(LostFoundPost::class, 'post_id');
    }

    public function claimant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimant_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_ACCEPTED;
    }

    public function isDisputed(): bool
    {
        return $this->status === self::STATUS_DISPUTED;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [
            self::STATUS_REJECTED,
            self::STATUS_WITHDRAWN,
            self::STATUS_CANCELLED,
            self::STATUS_COMPLETED,
            self::STATUS_EXPIRED,
        ], true);
    }

    public function hasHeldReward(): bool
    {
        return $this->reward_amount > 0
            && $this->reward_escrowed_at !== null
            && $this->reward_released_at === null
            && $this->reward_refunded_at === null;
    }

    public function canBeWithdrawn(): bool
    {
        return $this->isPending();
    }

    public function canBeDisputed(): bool
    {
        return $this->isAccepted() || $this->isDisputed();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Waiting for the poster',
            self::STATUS_ACCEPTED => 'Claim accepted — arrange handover',
            self::STATUS_REJECTED => 'Declined',
            self::STATUS_WITHDRAWN => 'Withdrawn',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_COMPLETED => 'Completed',
            self::STATUS_DISPUTED => 'In dispute',
            self::STATUS_EXPIRED => 'Expired',
            default => ucfirst((string) $this->status),
        };
    }
}
