<?php

namespace App\Modules\Dining\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiningReservation extends Model
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_SEATED = 'seated';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUSES = [
        self::STATUS_CONFIRMED,
        self::STATUS_SEATED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_NO_SHOW,
    ];

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'dining_venue_id',
        'dining_table_id',
        'provider_user_id',
        'status',
        'payment_status',
        'reservation_date',
        'reservation_time',
        'party_size',
        'guest_name',
        'guest_phone',
        'guest_email',
        'special_requests',
        'deposit_amount',
        'total',
        'currency',
        'refund_amount',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'seated_at',
        'completed_at',
        'settled_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reservation_date' => 'date',
            'party_size' => 'integer',
            'deposit_amount' => 'integer',
            'total' => 'integer',
            'refund_amount' => 'integer',
            'cancelled_at' => 'datetime',
            'seated_at' => 'datetime',
            'completed_at' => 'datetime',
            'settled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(DiningVenue::class, 'dining_venue_id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_SEATED]);
    }

    public function isGuest(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function isProvider(User $user): bool
    {
        return $this->provider_user_id !== null
            && (int) $this->provider_user_id === (int) $user->id;
    }

    public function canBeCancelled(): bool
    {
        if ($this->status !== self::STATUS_CONFIRMED) {
            return false;
        }

        return now()->lt($this->reservationDateAt());
    }

    public function isRefunded(): bool
    {
        return $this->payment_status === self::PAYMENT_REFUNDED;
    }

    public function reservationDateAt(): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse(
            $this->reservation_date->toDateString().' '.$this->reservation_time,
        );
    }
}
