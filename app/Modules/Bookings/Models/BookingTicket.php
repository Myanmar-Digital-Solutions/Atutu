<?php

namespace App\Modules\Bookings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingTicket extends Model
{
    public const STATUS_VALID = 'valid';

    public const STATUS_USED = 'used';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_VALID,
        self::STATUS_USED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_ticket_order_id',
        'booking_ticket_type_id',
        'booking_event_id',
        'user_id',
        'code',
        'attendee_name',
        'attendee_email',
        'seat',
        'status',
        'checked_in_at',
        'checked_in_by',
        'issued_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(BookingTicketOrder::class, 'booking_ticket_order_id');
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(BookingTicketType::class, 'booking_ticket_type_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'booking_event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    public function scopeValid(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VALID);
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_VALID;
    }

    public function isOwner(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }
}
