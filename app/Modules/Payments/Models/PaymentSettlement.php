<?php

namespace App\Modules\Payments\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Durable record of how a Payment was settled into its module (order, invoice,
 * ride, private sale, ...). One row per payment, written idempotently so a
 * replayed provider callback cannot emit a second settlement event.
 */
class PaymentSettlement extends Model
{
    public const STATUS_SETTLED = 'settled';

    public const STATUS_PENDING = 'pending';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'payment_id',
        'module',
        'event',
        'status',
        'amount',
        'commission_amount',
        'currency',
        'reference',
        'handler',
        'attempts',
        'error',
        'metadata',
        'settled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'commission_amount' => 'integer',
            'attempts' => 'integer',
            'metadata' => 'array',
            'settled_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @param  Builder<PaymentSettlement>  $query
     * @return Builder<PaymentSettlement>
     */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->whereHas('payment', fn (Builder $payment) => $payment->where('user_id', $userId));
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_SETTLED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
