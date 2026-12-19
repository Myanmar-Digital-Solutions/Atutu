<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of diamonds, and the balance the movement left behind.
 *
 * `amount` is signed and `balance_after` is written in the same statement, so a support
 * answer about a missing diamond is a read of this table rather than a reconstruction.
 */
class MateWalletEntry extends Model
{
    public const REASON_PURCHASE = 'purchase';

    public const REASON_DAILY_GRANT = 'daily_grant';

    public const REASON_GIFT = 'gift_sent';

    public const REASON_GIFT_RECEIVED = 'gift_received';

    public const REASON_AVATAR = 'avatar_bought';

    public const REASON_VIP = 'vip_bought';

    public const REASON_REFUND = 'refund';

    public const REASON_ADMIN = 'admin_adjust';

    protected $table = 'mate_wallet_entries';

    protected $fillable = [
        'wallet_id',
        'user_id',
        'amount',
        'balance_after',
        'reason',
        'note',
        'reference_type',
        'reference_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(MateWallet::class, 'wallet_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): BelongsTo
    {
        return $this->morphTo();
    }
}
