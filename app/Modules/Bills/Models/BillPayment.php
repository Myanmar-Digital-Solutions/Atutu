<?php

namespace App\Modules\Bills\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillPayment extends Model
{
    public const KIND_TOPUP = 'topup';

    public const KIND_DATA = 'data';

    public const KIND_BILL = 'bill';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'bill_provider_id',
        'bill_product_id',
        'bill_account_id',
        'kind',
        'account_number',
        'customer_name',
        'amount',
        'fee',
        'total',
        'currency',
        'status',
        'wallet_transaction_id',
        'paid_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'fee' => 'integer',
            'total' => 'integer',
            'paid_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(BillProvider::class, 'bill_provider_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(BillProduct::class, 'bill_product_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BillAccount::class, 'bill_account_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }
}
