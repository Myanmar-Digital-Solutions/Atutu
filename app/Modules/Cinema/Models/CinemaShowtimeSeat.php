<?php

namespace App\Modules\Cinema\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CinemaShowtimeSeat extends Model
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_SOLD = 'sold';

    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_SOLD,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cinema_showtime_id',
        'seat_code',
        'row_label',
        'seat_number',
        'status',
        'cinema_ticket_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seat_number' => 'integer',
            'cinema_ticket_id' => 'integer',
        ];
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(CinemaShowtime::class, 'cinema_showtime_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(CinemaTicket::class, 'cinema_ticket_id');
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_AVAILABLE);
    }
}
