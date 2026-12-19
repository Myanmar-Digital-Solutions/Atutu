<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One borrowed title for one member. Kept separate from `product_grants` because a grant
 * is forever and has no expiry column, and a rental that outlived its period must stop
 * opening — access is this row's `ends_at`, not the absence of a grant.
 *
 * `daily_rate` and `days_billed` are copied from the plan at charge time. A plan repriced
 * next month must not silently revalue a debt that was already settled, and a refund has
 * to be prorated from what this member actually paid.
 */
class EBookRental extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_EXPIRED, self::STATUS_CANCELLED];

    protected $table = 'ebook_rentals';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'plan_id',
        'status',
        'daily_rate',
        'days_billed',
        'amount_billed',
        'refund_amount',
        'started_at',
        'ends_at',
        'next_bill_at',
        'last_billed_at',
        'reminded_at',
        'cancelled_at',
        'auto_renew',
        'cancel_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily_rate' => 'decimal:2',
            'days_billed' => 'integer',
            'amount_billed' => 'integer',
            'refund_amount' => 'integer',
            'started_at' => 'datetime',
            'ends_at' => 'datetime',
            'next_bill_at' => 'datetime',
            'last_billed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'auto_renew' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(EBookRentalPlan::class, 'plan_id');
    }

    public function earnings(): HasMany
    {
        return $this->hasMany(EBookRentalEarning::class, 'rental_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->where('ends_at', '>', now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->whereNotNull('next_bill_at')->where('next_bill_at', '<=', now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOverdueEnd(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->where('ends_at', '<=', now());
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->ends_at !== null && $this->ends_at->isFuture();
    }

    public function daysLeft(): int
    {
        if (! $this->isOpen()) {
            return 0;
        }

        return (int) max(0, now()->diffInDays($this->ends_at, false));
    }

    /**
     * Days still paid for but unused — the basis of a refund. Rounded down: a member who
     * borrowed for one day of a fortnight keeps a whole day's credit, not a fraction.
     */
    public function unusedDays(): int
    {
        if (! $this->isOpen()) {
            return 0;
        }

        $days = (int) ceil((float) now()->diffInSeconds($this->ends_at, false) / 86400);

        return max(0, min($days, (int) $this->days_billed));
    }

    public function refundAmount(): int
    {
        $rate = (float) $this->daily_rate;

        return $rate > 0 ? (int) round($this->unusedDays() * $rate) : 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'plan_id' => $this->plan_id === null ? null : (int) $this->plan_id,
            'status' => $this->status,
            'daily_rate' => round((float) $this->daily_rate, 2),
            'days_billed' => (int) $this->days_billed,
            'days_unused' => $this->unusedDays(),
            'amount_billed' => (int) $this->amount_billed,
            'refund_amount' => (int) $this->refund_amount,
            'auto_renew' => (bool) $this->auto_renew,
            'started_at' => optional($this->started_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'next_bill_at' => optional($this->next_bill_at)->toIso8601String(),
            'days_left' => $this->daysLeft(),
            'open' => $this->isOpen(),
        ];
    }
}
