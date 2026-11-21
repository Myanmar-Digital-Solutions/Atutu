<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeEscrowHold extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_FUNDED = 'funded';

    public const STATUS_PARTIALLY_RELEASED = 'partially_released';

    public const STATUS_RELEASED = 'released';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_FROZEN = 'frozen';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_FUNDED,
        self::STATUS_PARTIALLY_RELEASED,
        self::STATUS_RELEASED,
        self::STATUS_REFUNDED,
        self::STATUS_FROZEN,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'currency',
        'currency_exponent',
        'amount',
        'released_amount',
        'refunded_amount',
        'settlement_currency',
        'settlement_amount',
        'commission_bps',
        'commission_amount',
        'status',
        'funding_payment_id',
        'funded_at',
        'auto_release_at',
        'frozen_at',
        'freeze_reason',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'currency_exponent' => 'integer',
            'amount' => 'integer',
            'released_amount' => 'integer',
            'refunded_amount' => 'integer',
            'settlement_amount' => 'integer',
            'commission_bps' => 'integer',
            'commission_amount' => 'integer',
            'funded_at' => 'datetime',
            'auto_release_at' => 'datetime',
            'frozen_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(TradeEscrowEntry::class, 'hold_id')->oldest('id');
    }

    public function remaining(): int
    {
        return max(0, (int) $this->amount - (int) $this->released_amount - (int) $this->refunded_amount);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_FUNDED,
            self::STATUS_PARTIALLY_RELEASED,
            self::STATUS_FROZEN,
        ], true);
    }
}
