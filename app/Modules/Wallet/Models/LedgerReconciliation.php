<?php

namespace App\Modules\Wallet\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerReconciliation extends Model
{
    public const STATUS_MATCHED = 'matched';

    public const STATUS_VARIANCE = 'variance';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'currency',
        'provider_amount',
        'ledger_amount',
        'variance',
        'status',
        'payment_count',
        'details',
        'reconciled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider_amount' => 'integer',
            'ledger_amount' => 'integer',
            'variance' => 'integer',
            'payment_count' => 'integer',
            'details' => 'array',
            'reconciled_at' => 'datetime',
        ];
    }

    public function isMatched(): bool
    {
        return $this->status === self::STATUS_MATCHED;
    }
}
