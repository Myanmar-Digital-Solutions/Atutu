<?php

namespace App\Modules\Savings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsTransaction extends Model
{
    public const TYPE_DEPOSIT = 'deposit';

    public const TYPE_INTEREST = 'interest';

    public const TYPE_WITHDRAWAL = 'withdrawal';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_DEPOSIT,
        self::TYPE_INTEREST,
        self::TYPE_WITHDRAWAL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'savings_account_id',
        'user_id',
        'type',
        'amount',
        'balance_after',
        'description',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_after' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SavingsAccount::class, 'savings_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
