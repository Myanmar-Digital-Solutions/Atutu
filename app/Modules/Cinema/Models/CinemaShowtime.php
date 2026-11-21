<?php

namespace App\Modules\Cinema\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class CinemaShowtime extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_SETTLED = 'settled';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_CANCELLED,
        self::STATUS_SETTLED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cinema_venue_id',
        'cinema_movie_id',
        'screen_name',
        'starts_at',
        'ends_at',
        'base_price',
        'currency',
        'total_seats',
        'seats_sold',
        'status',
        'sales_start_at',
        'sales_end_at',
        'settled_at',
        'seat_layout',
        'cancelled_at',
        'cancel_reason',
        'cancelled_by',
        'reminder_sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'base_price' => 'integer',
            'total_seats' => 'integer',
            'seats_sold' => 'integer',
            'sales_start_at' => 'datetime',
            'sales_end_at' => 'datetime',
            'settled_at' => 'datetime',
            'seat_layout' => 'array',
            'cancelled_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
        ];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(CinemaVenue::class, 'cinema_venue_id');
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(CinemaMovie::class, 'cinema_movie_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(CinemaOrder::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(CinemaTicket::class);
    }

    public function seats(): HasMany
    {
        return $this->hasMany(CinemaShowtimeSeat::class);
    }

    public function waitlistEntries(): HasMany
    {
        return $this->hasMany(CinemaWaitlistEntry::class);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('starts_at', '>=', now());
    }

    public function hasSeatSelection(): bool
    {
        return is_array($this->seat_layout) && (int) ($this->seat_layout['rows'] ?? 0) > 0;
    }

    public function seatsAvailable(): int
    {
        if (! $this->hasSeatSelection()) {
            return $this->seatsRemaining();
        }

        $available = $this->relationLoaded('seats')
            ? $this->seats->where('status', CinemaShowtimeSeat::STATUS_AVAILABLE)->count()
            : $this->seats()->where('status', CinemaShowtimeSeat::STATUS_AVAILABLE)->count();

        return max(0, min($available, $this->seatsRemaining()));
    }

    public function isSoldOut(): bool
    {
        return $this->seatsRemaining() <= 0 || ($this->hasSeatSelection() && $this->seatsAvailable() <= 0);
    }

    public function canAcceptWaitlist(): bool
    {
        return $this->status === self::STATUS_SCHEDULED
            && $this->starts_at !== null
            && $this->starts_at->isFuture()
            && $this->isSoldOut();
    }

    public function seatsRemaining(): int
    {
        return max(0, (int) $this->total_seats - (int) $this->seats_sold);
    }

    public function isOnSale(?Carbon $at = null): bool
    {
        $at ??= now();

        if ($this->status !== self::STATUS_SCHEDULED || $this->starts_at === null || $this->starts_at->lte($at)) {
            return false;
        }

        if ($this->sales_start_at !== null && $at->lt($this->sales_start_at)) {
            return false;
        }

        if ($this->sales_end_at !== null && $at->gt($this->sales_end_at)) {
            return false;
        }

        return $this->seatsRemaining() > 0;
    }

    public function hasEnded(): bool
    {
        $end = $this->ends_at ?? $this->starts_at?->copy()->addMinutes((int) ($this->movie?->duration_minutes ?? 120));

        return $end !== null && $end->isPast();
    }

    public function isProvider(User $user): bool
    {
        return $this->venue?->provider_user_id !== null
            && (int) $this->venue->provider_user_id === (int) $user->id;
    }
}
