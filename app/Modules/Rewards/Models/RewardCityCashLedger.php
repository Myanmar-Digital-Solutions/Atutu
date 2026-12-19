<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Every movement of City Cash, with the balance after it. `reference_type` and
 * `reference_id` point at whatever opened the movement (a voucher, a gift order,
 * a top-up) without a foreign key, so deleting that record keeps the audit trail.
 */
class RewardCityCashLedger extends Model
{
    public const DIRECTION_CREDIT = 'credit';

    public const DIRECTION_DEBIT = 'debit';

    /** @var list<string> */
    public const DIRECTIONS = [
        self::DIRECTION_CREDIT,
        self::DIRECTION_DEBIT,
    ];

    public const REASON_POINTS_CONVERTED = 'points_converted';

    public const REASON_GIFT_PURCHASE = 'gift_purchase';

    public const REASON_TOPUP = 'topup';

    public const REASON_VOUCHER_PURCHASE = 'voucher_purchase';

    public const REASON_REFUND = 'refund';

    public const REASON_ADMIN_GRANT = 'admin_grant';

    public const REASON_ADMIN_DEDUCT = 'admin_deduct';

    /** @var list<string> */
    protected $fillable = [
        'account_id',
        'direction',
        'amount',
        'reason',
        'reference_type',
        'reference_id',
        'note',
        'balance_after',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'amount' => 'integer',
            'reference_id' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(RewardCityCashAccount::class, 'account_id');
    }

    /**
     * @param  Builder<RewardCityCashLedger>  $query
     * @return Builder<RewardCityCashLedger>
     */
    public function scopeCredits(Builder $query): Builder
    {
        return $query->where('direction', self::DIRECTION_CREDIT);
    }

    /**
     * @param  Builder<RewardCityCashLedger>  $query
     * @return Builder<RewardCityCashLedger>
     */
    public function scopeDebits(Builder $query): Builder
    {
        return $query->where('direction', self::DIRECTION_DEBIT);
    }
}