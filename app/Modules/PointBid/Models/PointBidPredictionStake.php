<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidPredictionStake extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_WON,
        self::STATUS_LOST,
        self::STATUS_REFUNDED,
    ];

    protected $table = 'pointbid_prediction_stakes';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_prediction_id',
        'pointbid_prediction_option_id',
        'user_id',
        'points',
        'weight_bps',
        'effective_points',
        'status',
        'payout_points',
        'settled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pointbid_prediction_id' => 'integer',
            'pointbid_prediction_option_id' => 'integer',
            'user_id' => 'integer',
            'points' => 'integer',
            'weight_bps' => 'integer',
            'effective_points' => 'integer',
            'payout_points' => 'integer',
            'settled_at' => 'datetime',
        ];
    }

    public function prediction(): BelongsTo
    {
        return $this->belongsTo(PointBidPrediction::class, 'pointbid_prediction_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(PointBidPredictionOption::class, 'pointbid_prediction_option_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
