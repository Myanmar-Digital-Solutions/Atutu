<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mobile top-up bought with City Cash or points. The delivery reference is what
 * the operator's response carries back, so a retry can be matched to the first try.
 */
class RewardTelcoTopup extends Model
{
    public const PAID_WITH_POINTS = 'points';

    public const PAID_WITH_CITY_CASH = 'city_cash';

    /** @var list<string> */
    public const PAID_WITH = [
        self::PAID_WITH_POINTS,
        self::PAID_WITH_CITY_CASH,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_DELIVERED,
        self::STATUS_FAILED,
    ];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'operator_id',
        'phone',
        'amount',
        'paid_with',
        'points_spent',
        'city_cash_spent',
        'status',
        'delivery_reference',
        'delivered_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'operator_id' => 'integer',
            'amount' => 'integer',
            'points_spent' => 'integer',
            'city_cash_spent' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(RewardTelcoOperator::class, 'operator_id');
    }

    /**
     * @param  Builder<RewardTelcoTopup>  $query
     * @return Builder<RewardTelcoTopup>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}