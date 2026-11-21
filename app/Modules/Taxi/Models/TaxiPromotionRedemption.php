<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiPromotionRedemption extends Model
{
    public const STATUS_APPLIED = 'applied';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'promotion_id',
        'user_id',
        'ride_id',
        'quote_id',
        'code',
        'discount_amount',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_amount' => 'integer',
        ];
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(TaxiPromotion::class, 'promotion_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(TaxiRide::class, 'ride_id');
    }
}
