<?php

namespace App\Modules\BusinessAccounts\Models;

use App\Modules\Payments\Models\Payment;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'vendor_id',
        'business_plan_id',
        'status',
        'price_paid',
        'currency',
        'payment_id',
        'auto_renew',
        'renewal_count',
        'renewal_failures',
        'expiry_reminder_stage',
        'proration_credit',
        'renewed_from_id',
        'renewed_at',
        'starts_at',
        'ends_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_paid' => 'integer',
            'auto_renew' => 'boolean',
            'renewal_count' => 'integer',
            'renewal_failures' => 'integer',
            'expiry_reminder_stage' => 'integer',
            'proration_credit' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'renewed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BusinessPlan::class, 'business_plan_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_id');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(self::class, 'renewed_from_id');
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
                ->orWhere('ends_at', '>', $now));
    }

    public function isCurrent(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function daysRemaining(): int
    {
        if ($this->ends_at === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($this->ends_at, false) / 86400));
    }

    public function scopeDueForRenewal(Builder $query, ?\DateTimeInterface $until = null): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $until ?? now()->addDays(
                max(1, (int) config('atutu.business_accounts.renewal_ahead_days', 3)),
            ));
    }
}
