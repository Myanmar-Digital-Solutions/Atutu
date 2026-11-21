<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidGamificationStat extends Model
{
    protected $table = 'pointbid_gamification_stats';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'score',
        'wins',
        'losses',
        'prediction_wins',
        'prediction_losses',
        'auction_wins',
        'auction_losses',
        'current_streak',
        'best_streak',
        'last_outcome',
        'last_played_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'wins' => 'integer',
            'losses' => 'integer',
            'prediction_wins' => 'integer',
            'prediction_losses' => 'integer',
            'auction_wins' => 'integer',
            'auction_losses' => 'integer',
            'current_streak' => 'integer',
            'best_streak' => 'integer',
            'last_played_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
