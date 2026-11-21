<?php

namespace App\Modules\Memberships\Models;

use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MembershipSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'membership_plan_id',
        'status',
        'billing_cycle',
        'period_days',
        'price_paid',
        'base_price',
        'discount_amount',
        'currency',
        'payment_id',
        'starts_at',
        'ends_at',
        'cancelled_at',
        'auto_renew',
        'renewal_count',
        'renewal_failures',
        'expiry_reminder_stage',
        'proration_credit',
        'is_trial',
        'trial_ends_at',
        'grace_ends_at',
        'is_comped',
        'renewed_at',
        'refunded_at',
        'switched_from_plan_id',
        'granted_by_id',
        'refunded_by_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_days' => 'integer',
            'price_paid' => 'integer',
            'base_price' => 'integer',
            'discount_amount' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'auto_renew' => 'boolean',
            'renewal_count' => 'integer',
            'renewal_failures' => 'integer',
            'expiry_reminder_stage' => 'integer',
            'proration_credit' => 'integer',
            'is_trial' => 'boolean',
            'trial_ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'is_comped' => 'boolean',
            'renewed_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function switchedFromPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'switched_from_plan_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_id');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by_id');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        $now = now();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>', $now)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotNull('grace_ends_at')
                    ->where('grace_ends_at', '>', $now)));
    }

    public function scopeDueForRenewal(Builder $query, ?\DateTimeInterface $until = null): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $until ?? now()->addDays(
                max(1, (int) config('atutu.memberships.renewal_ahead_days', 3)),
            ));
    }

    public function isCurrent(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture() || $this->isInGrace());
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isYearly(): bool
    {
        return $this->billing_cycle === MembershipPlan::CYCLE_YEARLY;
    }

    public function isInGrace(): bool
    {
        return $this->grace_ends_at !== null
            && $this->grace_ends_at->isFuture()
            && $this->ends_at !== null
            && $this->ends_at->isPast();
    }

    public function isTrial(): bool
    {
        return $this->is_trial === true;
    }

    public function isRefunded(): bool
    {
        return $this->refunded_at !== null;
    }

    public function daysRemaining(): int
    {
        $until = $this->isInGrace() ? $this->grace_ends_at : $this->ends_at;

        if ($until === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($until, false) / 86400));
    }
}
