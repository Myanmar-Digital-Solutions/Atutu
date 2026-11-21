<?php

namespace App\Modules\Tours\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TourBooking extends Model
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUSES = [
        self::STATUS_CONFIRMED,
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
        'tour_id',
        'tour_departure_id',
        'provider_user_id',
        'status',
        'payment_status',
        'participants',
        'contact_name',
        'contact_phone',
        'contact_email',
        'notes',
        'subtotal',
        'service_fee',
        'total',
        'currency',
        'refund_amount',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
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
            'participants' => 'integer',
            'subtotal' => 'integer',
            'service_fee' => 'integer',
            'total' => 'integer',
            'refund_amount' => 'integer',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'settled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    public function departure(): BelongsTo
    {
        return $this->belongsTo(TourDeparture::class, 'tour_departure_id');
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
        return $query->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_COMPLETED]);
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
        return $this->status === self::STATUS_CONFIRMED
            && $this->departure !== null
            && $this->departure->starts_at->isFuture();
    }
}
