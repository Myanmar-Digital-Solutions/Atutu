<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member's diamond balance.
 *
 * Diamonds are Mate-only. They buy a gift, a hat, and VIP days, and they never leave: there
 * is no withdrawal path and no conversion back to ATT, which is the whole reason they can be
 * handed out generously without turning the social layer into an exchange.
 */
class MateWallet extends Model
{
    protected $table = 'mate_wallets';

    protected $fillable = ['user_id', 'diamonds', 'lifetime_earned', 'lifetime_spent'];

    protected function casts(): array
    {
        return [
            'diamonds' => 'integer',
            'lifetime_earned' => 'integer',
            'lifetime_spent' => 'integer',
            'daily_grant_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(MateWalletEntry::class, 'wallet_id');
    }

    public static function forUser(int $userId): self
    {
        $wallet = self::query()->where('user_id', $userId)->first();

        return $wallet ?? self::query()->create(['user_id' => $userId]);
    }

    /**
     * The row, locked to this connection, for the length of the surrounding transaction.
     *
     * Two gifts sent from two devices in the same second must not both read a balance of 100
     * and both succeed, so every spend goes through here rather than through `forUser()`.
     */
    public static function lockForUser(int $userId): self
    {
        $wallet = self::query()->where('user_id', $userId)->lockForUpdate()->first();

        return $wallet ?? self::query()->create(['user_id' => $userId]);
    }
}
