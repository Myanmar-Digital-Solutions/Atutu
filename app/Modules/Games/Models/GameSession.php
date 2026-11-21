<?php

namespace App\Modules\Games\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member opening one game — the row `plays_count` is built from, and the
 * receipt a score claim is checked against.
 */
class GameSession extends Model
{
    public const SOURCE_WEB = 'web';

    public const SOURCE_ANDROID = 'android';

    public const SOURCE_IOS = 'ios';

    public const SOURCES = [self::SOURCE_WEB, self::SOURCE_ANDROID, self::SOURCE_IOS];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'game_id',
        'user_id',
        'ip_hash',
        'source',
    ];

    /**
     * @return BelongsTo<Game, self>
     */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
