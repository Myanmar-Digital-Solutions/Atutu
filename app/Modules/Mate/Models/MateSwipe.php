<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One decision about one person, in one deck.
 *
 * The row is what stops a card coming back twice: a member who passed on someone should not
 * meet them again tomorrow, and a member who liked them should not have to like them twice to
 * make a match. That is a uniqueness constraint, not a cache.
 */
class MateSwipe extends Model
{
    public const DECKS = ['soul', 'voice'];

    public const LIKES = ['like', 'super'];

    public const ACTIONS = ['like', 'super', 'pass'];

    protected $table = 'mate_swipes';

    protected $fillable = ['from_user_id', 'to_user_id', 'deck', 'action'];

    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function liked(): bool
    {
        return in_array($this->action, self::LIKES, true);
    }

    /**
     * Everyone this member has already decided about, so the deck can exclude them.
     *
     * @return list<int>
     */
    public static function decidedUserIds(int $userId, string $deck): array
    {
        return self::query()
            ->where('from_user_id', $userId)
            ->where('deck', $deck)
            ->pluck('to_user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public static function likesSentTo(int $userId): int
    {
        return self::query()->where('to_user_id', $userId)->whereIn('action', self::LIKES)->count();
    }

    public static function hasLiked(int $from, int $to, string $deck): bool
    {
        return self::query()
            ->where('from_user_id', $from)
            ->where('to_user_id', $to)
            ->where('deck', $deck)
            ->whereIn('action', self::LIKES)
            ->exists();
    }
}
