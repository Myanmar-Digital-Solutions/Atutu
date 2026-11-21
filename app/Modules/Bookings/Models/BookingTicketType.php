<?php

namespace App\Modules\Bookings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class BookingTicketType extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_event_id',
        'name',
        'description',
        'price',
        'quantity_total',
        'quantity_sold',
        'min_per_order',
        'max_per_order',
        'section',
        'sales_start_at',
        'sales_end_at',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'quantity_total' => 'integer',
            'quantity_sold' => 'integer',
            'min_per_order' => 'integer',
            'max_per_order' => 'integer',
            'sales_start_at' => 'datetime',
            'sales_end_at' => 'datetime',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'booking_event_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(BookingTicket::class, 'booking_ticket_type_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function remaining(): int
    {
        return max(0, $this->quantity_total - $this->quantity_sold);
    }

    public function isSoldOut(): bool
    {
        return $this->remaining() <= 0;
    }

    public function isOnSale(?Carbon $at = null): bool
    {
        $at ??= now();

        if (! $this->is_active || $this->isSoldOut()) {
            return false;
        }

        if ($this->sales_start_at !== null && $at->lt($this->sales_start_at)) {
            return false;
        }

        return $this->sales_end_at === null || $at->lte($this->sales_end_at);
    }
}
