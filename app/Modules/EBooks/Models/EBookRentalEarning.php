<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One creator's cut of one collected rental charge. Kept as its own row rather than
 * folded onto the rental because a single charge can pay an author, a translator and
 * the seller, and an early return reverses each at the same proportion it was earned.
 */
class EBookRentalEarning extends Model
{
    protected $table = 'ebook_rental_earnings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'rental_id',
        'user_id',
        'role',
        'share_bps',
        'amount',
        'reversed_amount',
        'wallet_transaction_id',
        'reversal_transaction_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rental_id' => 'integer',
            'user_id' => 'integer',
            'share_bps' => 'integer',
            'amount' => 'integer',
            'reversed_amount' => 'integer',
            'wallet_transaction_id' => 'integer',
            'reversal_transaction_id' => 'integer',
        ];
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(EBookRental::class, 'rental_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function reversalTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'reversal_transaction_id');
    }

    public function netAmount(): int
    {
        return max(0, (int) $this->amount - (int) $this->reversed_amount);
    }
}
