<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member asking for one slot on one gig, and — once accepted — the record of
 * whether that slot was actually paid.
 *
 * The unique key on (gig, worker) is what makes a double-tap on "accept" harmless;
 * the status is the only thing that says whether the money has moved.
 */
class GigApplication extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DONE = 'done';

    public const STATUS_RELEASED = 'released';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_ACCEPTED,
        self::STATUS_DONE,
        self::STATUS_RELEASED,
        self::STATUS_DECLINED,
        self::STATUS_WITHDRAWN,
        self::STATUS_REVERSED,
    ];

    /**
     * Rows that occupy a slot on the gig.
     *
     * @var list<string>
     */
    public const TAKEN_STATUSES = [
        self::STATUS_ACCEPTED,
        self::STATUS_DONE,
        self::STATUS_RELEASED,
    ];

    /**
     * Rows the poster still has to act on.
     *
     * @var list<string>
     */
    public const WAITING_STATUSES = [
        self::STATUS_ACCEPTED,
        self::STATUS_DONE,
    ];

    /**
     * A row created by firstOrCreate() never reads the column default back from
     * the database, so the status has to live here too or a brand new request
     * looks like it has already been answered.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => self::STATUS_SUBMITTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'gig_id',
        'worker_user_id',
        'message',
        'status',
        'payout_amount',
        'wallet_transaction_id',
        'accepted_at',
        'work_done_at',
        'released_at',
        'rating',
        'rating_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payout_amount' => 'integer',
            'accepted_at' => 'datetime',
            'work_done_at' => 'datetime',
            'released_at' => 'datetime',
            'rating' => 'integer',
        ];
    }

    public function gig(): BelongsTo
    {
        return $this->belongsTo(Gig::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_user_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }

    public function holdsSlot(): bool
    {
        return in_array($this->status, self::TAKEN_STATUSES, true);
    }

    /**
     * The slot was given and the wage is still owed.
     */
    public function isPayable(): bool
    {
        return in_array($this->status, self::WAITING_STATUSES, true);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_RELEASED;
    }

    public function scopeTaken(Builder $query): Builder
    {
        return $query->whereIn('status', self::TAKEN_STATUSES);
    }

    public function scopeWaiting(Builder $query): Builder
    {
        return $query->whereIn('status', self::WAITING_STATUSES);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('worker_user_id', $userId);
    }
}
