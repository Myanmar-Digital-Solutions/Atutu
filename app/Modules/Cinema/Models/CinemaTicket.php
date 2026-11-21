<?php

namespace App\Modules\Cinema\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CinemaTicket extends Model
{
    public const STATUS_VALID = 'valid';

    public const STATUS_USED = 'used';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cinema_order_id',
        'cinema_showtime_id',
        'cinema_movie_id',
        'user_id',
        'code',
        'seat',
        'attendee_name',
        'attendee_email',
        'status',
        'cinema_seat_id',
        'seat_row',
        'seat_number',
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
            'cinema_seat_id' => 'integer',
            'seat_number' => 'integer',
            'checked_in_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CinemaOrder::class, 'cinema_order_id');
    }

    public function showtime(): BelongsTo
    {
        return $this->belongsTo(CinemaShowtime::class, 'cinema_showtime_id');
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(CinemaMovie::class, 'cinema_movie_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function seat(): BelongsTo
    {
        return $this->belongsTo(CinemaShowtimeSeat::class, 'cinema_seat_id');
    }
}
