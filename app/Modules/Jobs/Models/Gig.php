<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A day's work somebody is willing to pay for: a wage, a place, a date.
 *
 * The row owns the money trail. `escrow_amount` is what left the poster's wallet
 * when the job went live and `released_amount` / `refunded_amount` are what has
 * since left the hold, so the amount still parked in clearing is always
 * escrow minus released minus refunded — never a separate number that can drift.
 */
class Gig extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_OPEN = 'open';

    public const STATUS_WORKING = 'working';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_OPEN,
        self::STATUS_WORKING,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const ESCROW_NONE = 'none';

    public const ESCROW_HELD = 'held';

    public const ESCROW_PARTIAL = 'partial';

    public const ESCROW_SETTLED = 'settled';

    public const WAGE_JOB = 'job';

    public const WAGE_HOUR = 'hour';

    public const WAGE_DAY = 'day';

    public const WAGE_UNITS = [
        self::WAGE_JOB,
        self::WAGE_HOUR,
        self::WAGE_DAY,
    ];

    public const CATEGORY_LOAD = 'load_carry';

    public const CATEGORY_CLEAN = 'cleaning';

    public const CATEGORY_SHOP = 'shop_help';

    public const CATEGORY_FARM = 'farm';

    public const CATEGORY_EVENT = 'event';

    public const CATEGORY_DELIVERY = 'delivery';

    public const CATEGORY_REPAIR = 'repair';

    public const CATEGORY_OTHER = 'other';

    /**
     * @var list<string>
     */
    public const CATEGORIES = [
        self::CATEGORY_LOAD,
        self::CATEGORY_CLEAN,
        self::CATEGORY_SHOP,
        self::CATEGORY_FARM,
        self::CATEGORY_EVENT,
        self::CATEGORY_DELIVERY,
        self::CATEGORY_REPAIR,
        self::CATEGORY_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'poster_user_id',
        'title',
        'description',
        'category',
        'area',
        'latitude',
        'longitude',
        'wage_amount',
        'wage_currency',
        'wage_unit',
        'duration_hours',
        'slots',
        'filled_slots',
        'duty_on',
        'starts_at',
        'status',
        'escrow_amount',
        'released_amount',
        'refunded_amount',
        'escrow_status',
        'escrow_transaction_id',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'closed_at',
        'close_reason',
        'ratings_count',
        'rating_total',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duty_on' => 'date',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'wage_amount' => 'integer',
            'duration_hours' => 'integer',
            'slots' => 'integer',
            'filled_slots' => 'integer',
            'escrow_amount' => 'integer',
            'released_amount' => 'integer',
            'refunded_amount' => 'integer',
            'reviewed_at' => 'datetime',
            'closed_at' => 'datetime',
            'ratings_count' => 'integer',
            'rating_total' => 'integer',
        ];
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'poster_user_id');
    }

    public function escrowTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'escrow_transaction_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(GigApplication::class);
    }

    public function acceptedApplications(): HasMany
    {
        return $this->applications()->whereIn('status', GigApplication::TAKEN_STATUSES);
    }

    public function isPublished(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_WORKING], true);
    }

    public function isOpenForApplications(): bool
    {
        return $this->status === self::STATUS_OPEN && $this->hasSlot();
    }

    public function hasSlot(): bool
    {
        return $this->filled_slots < $this->slots;
    }

    public function heldAmount(): int
    {
        return max(0, $this->escrow_amount - $this->released_amount - $this->refunded_amount);
    }

    public function ratingAverage(): ?float
    {
        return $this->ratings_count > 0
            ? round($this->rating_total / $this->ratings_count, 2)
            : null;
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_WORKING]);
    }

    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('poster_user_id', $userId);
    }

    /**
     * Published jobs whose date has passed but whose hold has not been paid out
     * or returned — the backlog the expiry sweep and the admin queue work off.
     */
    public function scopeNeedsSettlement(Builder $query): Builder
    {
        return $query->where('escrow_status', '!=', self::ESCROW_NONE)
            ->whereRaw('(escrow_amount - released_amount - refunded_amount) > 0');
    }
}
