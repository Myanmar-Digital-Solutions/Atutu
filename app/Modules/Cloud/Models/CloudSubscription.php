<?php

namespace App\Modules\Cloud\Models;

use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One paid window of gigabytes.
 *
 * A member may hold several at once — 1 GB bought last month and 4 GB added today —
 * and the allowance is their sum, each with its own expiry. That is what buying
 * storage actually looks like: you do not cancel the disk you are using in order to
 * buy more of it.
 *
 * `grace_ends_at` covers a failed renewal, not an over-quota state. A renewal that
 * could not be paid leaves the bytes readable for a few days while the member is
 * told; what happens after that window closes is the deployment's `over_quota`
 * policy, and it is evaluated against the live allowance rather than stored here.
 */
class CloudSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    protected $table = 'cloud_subscriptions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'cloud_plan_id',
        'gigabytes',
        'billing_cycle',
        'period_days',
        'price_paid',
        'base_price',
        'discount_amount',
        'currency',
        'status',
        'starts_at',
        'ends_at',
        'grace_ends_at',
        'auto_renew',
        'is_trial',
        'is_comped',
        'trial_ends_at',
        'renewal_count',
        'renewal_failures',
        'expiry_reminder_stage',
        'payment_id',
        'granted_by_id',
        'refunded_by_id',
        'cancelled_at',
        'renewed_at',
        'refunded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gigabytes' => 'integer',
            'period_days' => 'integer',
            'price_paid' => 'integer',
            'base_price' => 'integer',
            'discount_amount' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'auto_renew' => 'boolean',
            'is_trial' => 'boolean',
            'is_comped' => 'boolean',
            'trial_ends_at' => 'datetime',
            'renewal_count' => 'integer',
            'renewal_failures' => 'integer',
            'expiry_reminder_stage' => 'integer',
            'cancelled_at' => 'datetime',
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
        return $this->belongsTo(CloudPlan::class, 'cloud_plan_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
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

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('price_paid', '>', 0);
    }

    public function scopeDueForRenewal(Builder $query, ?\DateTimeInterface $until = null): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $until ?? now()->addDays(
                max(1, (int) config('atutu.cloud.billing.renewal_ahead_days', 3)),
            ));
    }

    public function isCurrent(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture() || $this->isInGrace());
    }

    public function isInGrace(): bool
    {
        return $this->grace_ends_at !== null
            && $this->grace_ends_at->isFuture()
            && $this->ends_at !== null
            && $this->ends_at->isPast();
    }

    public function isRefunded(): bool
    {
        return $this->refunded_at !== null;
    }

    public function isYearly(): bool
    {
        return $this->billing_cycle === CloudPlan::CYCLE_YEARLY;
    }

    /**
     * Days the paid window still has. A row inside its renewal grace reports the
     * grace, because that is the date the member was told their files are safe until.
     */
    public function daysRemaining(): int
    {
        $until = $this->isInGrace() ? $this->grace_ends_at : $this->ends_at;

        if ($until === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($until, false) / 86400));
    }
}
