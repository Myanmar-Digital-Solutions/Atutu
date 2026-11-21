<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicTip extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'vendor_id',
        'user_id',
        'product_id',
        'amount',
        'fee',
        'net_amount',
        'currency',
        'message',
        'anonymous',
        'out_transaction_id',
        'in_transaction_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'fee' => 'integer',
            'net_amount' => 'integer',
            'anonymous' => 'boolean',
        ];
    }

    public function artist(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function fan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function outTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'out_transaction_id');
    }

    public function inTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'in_transaction_id');
    }
}
