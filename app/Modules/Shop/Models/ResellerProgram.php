<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One product a shop is willing to pay a stranger to sell.
 *
 * The rate is a slice of the vendor's own share, taken off the top of it at
 * checkout, so a program can never push a shop's payout below zero. A program
 * only appears in the reseller catalogue once an admin has approved it.
 */
class ResellerProgram extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'vendor_id',
        'product_id',
        'created_by',
        'commission_bps',
        'pitch',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'clicks_count',
        'sales_count',
        'paid_total',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commission_bps' => 'integer',
            'reviewed_at' => 'datetime',
            'clicks_count' => 'integer',
            'sales_count' => 'integer',
            'paid_total' => 'integer',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return HasMany<ResellerLink>
     */
    public function links(): HasMany
    {
        return $this->hasMany(ResellerLink::class, 'reseller_program_id');
    }

    /**
     * @return HasMany<ResellerEarning>
     */
    public function earnings(): HasMany
    {
        return $this->hasMany(ResellerEarning::class, 'reseller_program_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_REJECTED]);
    }

    /**
     * What one paid line of this product pays the member who sold it, never
     * more than the line is worth.
     */
    public function commissionOn(int $amount): int
    {
        return max(0, min($amount, intdiv($amount * $this->commission_bps, 10000)));
    }
}
