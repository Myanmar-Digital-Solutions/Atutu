<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * City Gift balance: kyat the programme holds for a member, credited when points
 * are redeemed as a cash equivalent and spent on gifts, airtime and vouchers.
 *
 * This is deliberately not the ATT wallet. No wallet debit means no ledger
 * reason, no MoneyBridge pairing and no settlement registration, and the balance
 * can never be mistaken for money the platform holds for a merchant.
 */
class RewardCityCashAccount extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'balance',
        'currency',
        'lifetime_credit',
        'lifetime_debit',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'balance' => 'integer',
            'lifetime_credit' => 'integer',
            'lifetime_debit' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ledger(): HasMany
    {
        return $this->hasMany(RewardCityCashLedger::class, 'account_id');
    }

    public function covers(int $amount): bool
    {
        return $amount <= 0 || (int) $this->balance >= $amount;
    }
}