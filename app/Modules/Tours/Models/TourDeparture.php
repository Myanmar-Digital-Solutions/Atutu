<?php

namespace App\Modules\Tours\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class TourDeparture extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_CANCELLED,
        self::STATUS_COMPLETED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tour_id',
        'starts_at',
        'ends_at',
        'capacity',
        'participants',
        'price',
        'status',
        'sales_start_at',
        'sales_end_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
            'participants' => 'integer',
            'price' => 'integer',
            'sales_start_at' => 'datetime',
            'sales_end_at' => 'datetime',
        ];
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(TourBooking::class);
    }

    public function priceFor(): int
    {
        return (int) ($this->price ?? $this->tour?->base_price ?? 0);
    }

    public function seatsRemaining(): int
    {
        return max(0, (int) $this->capacity - (int) $this->participants);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('starts_at', '>=', now());
    }

    public function scopeOnSale(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_SCHEDULED)
            ->where('starts_at', '>', now())
            ->where(fn (Builder $query) => $query->whereNull('sales_start_at')->orWhere('sales_start_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('sales_end_at')->orWhere('sales_end_at', '>=', now()))
            ->whereColumn('participants', '<', 'capacity');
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

    public function isProvider(User $user): bool
    {
        return $this->tour?->provider_user_id !== null
            && (int) $this->tour->provider_user_id === (int) $user->id;
    }
}
