<?php

namespace App\Modules\Cinema\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CinemaOrder extends Model
{
    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'cinema_showtime_id',
        'status',
        'payment_status',
        'subtotal',
        'service_fee',
        'total',
        'currency',
        'refund_amount',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'settled_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'service_fee' => 'integer',
            'total' => 'integer',
            'refund_amount' => 'integer',
            'cancelled_at' => 'datetime',
            'settled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(CinemaShowtime::class, 'cinema_showtime_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(CinemaTicket::class);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PAID);
    }

    public function isBuyer(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function canBeCancelled(): bool
    {
        return $this->status === self::STATUS_PAID
            && $this->showtime !== null
            && $this->showtime->starts_at->isFuture();
    }
}
