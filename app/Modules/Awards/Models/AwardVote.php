<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwardVote extends Model
{
    public const SOURCE_FREE = 'free';

    public const SOURCE_BOOST = 'boost';

    public const SOURCE_JURY = 'jury';

    public const SOURCES = [
        self::SOURCE_FREE,
        self::SOURCE_BOOST,
        self::SOURCE_JURY,
    ];

    /**
     * Append-only: a vote is evidence, so nothing here is ever rewritten in place.
     *
     * @var list<string>
     */
    protected $fillable = [
        'award_round_id',
        'award_nominee_id',
        'user_id',
        'source',
        'weight',
        'amount_paid',
        'wallet_transaction_id',
        'vote_day',
        'idempotency_key',
        'device_label',
        'ip_hash',
    ];

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'amount_paid' => 'integer',
            'vote_day' => 'date',
        ];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(AwardRound::class, 'award_round_id');
    }

    public function nominee(): BelongsTo
    {
        return $this->belongsTo(AwardNominee::class, 'award_nominee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function scopeFree(Builder $query): Builder
    {
        return $query->where('source', self::SOURCE_FREE);
    }

    public function scopeBoost(Builder $query): Builder
    {
        return $query->where('source', self::SOURCE_BOOST);
    }

    public function scopeToday(Builder $query): Builder
    {
        return $query->whereDate('vote_day', now()->toDateString());
    }
}
