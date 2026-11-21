<?php

namespace App\Modules\Wellness\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class WellnessAppointment extends Model
{
    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CHECKED_IN = 'checked_in';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUSES = [
        self::STATUS_CONFIRMED,
        self::STATUS_CHECKED_IN,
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
        'wellness_venue_id',
        'wellness_service_id',
        'provider_user_id',
        'status',
        'payment_status',
        'appointment_date',
        'start_time',
        'end_time',
        'guest_name',
        'guest_phone',
        'guest_email',
        'notes',
        'price',
        'service_fee',
        'total',
        'currency',
        'refund_amount',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'checked_in_at',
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
            'appointment_date' => 'date',
            'price' => 'integer',
            'service_fee' => 'integer',
            'total' => 'integer',
            'refund_amount' => 'integer',
            'cancelled_at' => 'datetime',
            'checked_in_at' => 'datetime',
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
        return $this->belongsTo(WellnessVenue::class, 'wellness_venue_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(WellnessService::class, 'wellness_service_id');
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
        return $query->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_CHECKED_IN]);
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

    public function startsAt(): Carbon
    {
        return Carbon::parse($this->appointment_date->toDateString().' '.$this->start_time);
    }

    public function canBeCancelled(): bool
    {
        return $this->status === self::STATUS_CONFIRMED && now()->lt($this->startsAt());
    }
}
