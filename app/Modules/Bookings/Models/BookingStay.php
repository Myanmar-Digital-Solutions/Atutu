<?php

namespace App\Modules\Bookings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BookingStay extends Model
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

    public const PAYMENT_STATUSES = [
        self::PAYMENT_PAID,
        self::PAYMENT_REFUNDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'booking_property_id',
        'booking_room_type_id',
        'provider_user_id',
        'status',
        'payment_status',
        'check_in',
        'check_out',
        'nights',
        'rooms',
        'guests',
        'guest_name',
        'guest_phone',
        'guest_email',
        'special_requests',
        'nightly_rate',
        'subtotal',
        'taxes',
        'service_fee',
        'total',
        'currency',
        'cancellation_policy',
        'cancellation_free_hours',
        'cancellation_refund_bps',
        'refund_amount',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'checked_in_at',
        'checked_out_at',
        'settled_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'check_in' => 'date',
            'check_out' => 'date',
            'nights' => 'integer',
            'rooms' => 'integer',
            'guests' => 'integer',
            'nightly_rate' => 'integer',
            'subtotal' => 'integer',
            'taxes' => 'integer',
            'service_fee' => 'integer',
            'total' => 'integer',
            'cancellation_free_hours' => 'integer',
            'cancellation_refund_bps' => 'integer',
            'refund_amount' => 'integer',
            'cancelled_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'settled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(BookingProperty::class, 'booking_property_id');
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(BookingRoomType::class, 'booking_room_type_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function review(): HasOne
    {
        return $this->hasOne(BookingStayReview::class);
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
            && now()->lt($this->check_in->copy()->startOfDay());
    }

    public function isRefunded(): bool
    {
        return $this->payment_status === self::PAYMENT_REFUNDED;
    }
}
