<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicRoyaltyEntry extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'vendor_id',
        'product_id',
        'play_event_id',
        'user_id',
        'amount',
        'currency',
        'status',
        'paid_at',
        'wallet_transaction_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function playEvent(): BelongsTo
    {
        return $this->belongsTo(MusicPlayEvent::class);
    }

    public function listener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }
}
