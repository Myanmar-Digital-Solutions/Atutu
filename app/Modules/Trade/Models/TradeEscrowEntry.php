<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeEscrowEntry extends Model
{
    public const TYPE_FUND = 'fund';

    public const TYPE_RELEASE = 'release';

    public const TYPE_REFUND = 'refund';

    public const TYPE_COMMISSION = 'commission';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'hold_id',
        'type',
        'amount',
        'settlement_amount',
        'milestone_id',
        'wallet_transaction_id',
        'payment_id',
        'actor_user_id',
        'note',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'settlement_amount' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(TradeEscrowHold::class, 'hold_id');
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(TradeOrderMilestone::class, 'milestone_id');
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
