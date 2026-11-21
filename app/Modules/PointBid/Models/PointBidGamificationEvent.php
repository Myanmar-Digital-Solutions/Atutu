<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidGamificationEvent extends Model
{
    public const GAME_PREDICTION = 'prediction';

    public const GAME_AUCTION = 'auction';

    public const OUTCOME_WIN = 'win';

    public const OUTCOME_LOSS = 'loss';

    public const OUTCOME_VOID = 'void';

    public const OUTCOMES = [
        self::OUTCOME_WIN,
        self::OUTCOME_LOSS,
        self::OUTCOME_VOID,
    ];

    protected $table = 'pointbid_gamification_events';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'game_type',
        'outcome',
        'subject_type',
        'subject_id',
        'points',
        'streak',
        'source_key',
        'metadata',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'points' => 'integer',
            'streak' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
