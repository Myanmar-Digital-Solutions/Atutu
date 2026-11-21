<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One viewer's decision that a clip was worth paying for.
 *
 * The row is the receipt for a wallet-to-wallet transfer: `amount` left the fan,
 * `fee` went to the platform and `net_amount` landed with the creator, and all three
 * numbers point back at the ledger entries that moved them.
 */
class ShortTip extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'short_id',
        'creator_id',
        'fan_id',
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

    public function short(): BelongsTo
    {
        return $this->belongsTo(Short::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function fan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fan_id');
    }

    public function outTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'out_transaction_id');
    }

    public function inTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'in_transaction_id');
    }

    public function scopeForCreator(Builder $query, User $creator): Builder
    {
        return $query->where('creator_id', $creator->id);
    }

    /**
     * What the creator kept, as a single number for the earnings panel.
     */
    public static function netFor(User $creator): int
    {
        return (int) static::query()->forCreator($creator)->sum('net_amount');
    }
}
