<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One paid-for play of one clip by one signed-in viewer.
 *
 * `pending` is not a failure — it means the platform revenue account had nothing to
 * cover the bonus at that moment. The backlog is paid when revenue returns, so a
 * creator's owed attention is never silently dropped.
 */
class ShortPlayBonus extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'short_id',
        'view_event_id',
        'viewer_id',
        'bonus_day',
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
            'bonus_day' => 'date',
            'paid_at' => 'datetime',
            'amount' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function short(): BelongsTo
    {
        return $this->belongsTo(Short::class);
    }

    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'viewer_id');
    }

    public function viewEvent(): BelongsTo
    {
        return $this->belongsTo(ShortViewEvent::class, 'view_event_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    public function scopeForCreator(Builder $query, User $creator): Builder
    {
        return $query->where('user_id', $creator->id);
    }

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    /**
     * ATT a creator has already been paid, which is what an earnings panel may promise.
     */
    public static function paidFor(User $creator): int
    {
        return (int) static::query()
            ->forCreator($creator)
            ->where('status', self::STATUS_PAID)
            ->sum('amount');
    }

    public static function owedFor(User $creator): int
    {
        return (int) static::query()
            ->forCreator($creator)
            ->where('status', self::STATUS_PENDING)
            ->sum('amount');
    }
}
