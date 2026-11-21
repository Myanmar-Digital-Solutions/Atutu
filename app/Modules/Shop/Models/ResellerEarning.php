<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One commission owed to one member for one sold line.
 *
 * The row is written before the wallet moves and carries the transaction id
 * afterwards, which is what makes a retried settlement harmless: the unique
 * key on (order item, reseller) means a second pass finds the row and stops.
 */
class ResellerEarning extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_REVERSED = 'reversed';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PAID,
        self::STATUS_REVERSED,
        self::STATUS_VOIDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reseller_link_id',
        'reseller_program_id',
        'user_id',
        'vendor_id',
        'order_id',
        'order_item_id',
        'amount',
        'currency',
        'rate_bps',
        'status',
        'wallet_transaction_id',
        'paid_at',
        'reversed_at',
        'hold_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'rate_bps' => 'integer',
            'paid_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(ResellerLink::class, 'reseller_link_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(ResellerProgram::class, 'reseller_program_id');
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isHeld(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function scopeHeld(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PAID);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }
}
