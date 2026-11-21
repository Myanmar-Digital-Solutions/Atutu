<?php

namespace App\Modules\Bookings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingInventory extends Model
{
    protected $table = 'booking_room_inventory';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_room_type_id',
        'date',
        'total_units',
        'booked_units',
        'price',
        'is_closed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'total_units' => 'integer',
            'booked_units' => 'integer',
            'price' => 'integer',
            'is_closed' => 'boolean',
        ];
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(BookingRoomType::class, 'booking_room_type_id');
    }

    public function remainingUnits(): int
    {
        if ($this->is_closed) {
            return 0;
        }

        return max(0, (int) $this->total_units - (int) $this->booked_units);
    }
}
