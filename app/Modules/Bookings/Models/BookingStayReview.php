<?php

namespace App\Modules\Bookings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingStayReview extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_stay_id',
        'booking_property_id',
        'user_id',
        'rating',
        'cleanliness',
        'location',
        'service',
        'value',
        'comment',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'cleanliness' => 'integer',
            'location' => 'integer',
            'service' => 'integer',
            'value' => 'integer',
        ];
    }

    public function stay(): BelongsTo
    {
        return $this->belongsTo(BookingStay::class, 'booking_stay_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(BookingProperty::class, 'booking_property_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
