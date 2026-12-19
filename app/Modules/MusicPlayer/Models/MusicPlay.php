<?php

namespace App\Modules\MusicPlayer\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One listen, appended and never edited.
 *
 * This table is a ledger rather than a table of state: history, "most played", and the
 * now-playing card are all read off it, and each needs a slightly different shape. Keeping
 * the writes append-only means the phone can resend a record after a crash without the
 * server having to decide whether that is a new listen or the old one, and it means a
 * member's history survives them deleting the playlist they heard the track from — hence
 * `playlist_id` nulls out on delete instead of cascading.
 *
 * The track's own text is copied here too. Playlists change, files get renamed, but what
 * the member heard on the 3rd of March should read the same in December.
 */
class MusicPlay extends Model
{
    /** The member's own file, played from the handset. */
    public const SOURCE_DEVICE = 'device';

    /** Streamed or opened from a Shop purchase. */
    public const SOURCE_SHOP = 'shop';

    /**
     * Mirrors MusicSource in the Flutter domain layer.
     *
     * @var list<string>
     */
    public const SOURCES = [
        self::SOURCE_DEVICE,
        self::SOURCE_SHOP,
    ];

    /**
     * How long after the last listen the player still counts as "now playing".
     *
     * A phone reports a stopped queue by simply going quiet about it, so a wall-clock
     * window is the only honest way to answer. Ten minutes is generous enough to cover a
     * paused track and short enough that nobody reads the card as stale.
     */
    public const RECENT_WINDOW_SECONDS = 600;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'playlist_id',
        'title',
        'artist',
        'album',
        'file_key',
        'duration_ms',
        'played_ms',
        'completed',
        'source',
        'device_id',
        'played_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'played_ms' => 'integer',
            'completed' => 'boolean',
            'played_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function listener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<MusicPlaylist, self>
     */
    public function playlist(): BelongsTo
    {
        return $this->belongsTo(MusicPlaylist::class, 'playlist_id');
    }

    /**
     * @param  Builder<MusicPlay>  $query
     * @return Builder<MusicPlay>
     */
    public function scopeOfUser(Builder $query, User|int $user): Builder
    {
        return $query->where('user_id', $user instanceof User ? $user->id : $user);
    }

    /**
     * @param  Builder<MusicPlay>  $query
     * @return Builder<MusicPlay>
     */
    public function scopeInLast(Builder $query, int $seconds): Builder
    {
        return $query->where('played_at', '>=', now()->subSeconds($seconds));
    }

    /**
     * The listen that drives the now-playing card, or null.
     *
     * Only ever null-checked through this method so the window is stated once; the caller
     * who gets null has nothing to draw and must say so rather than guess.
     */
    public static function recentFor(User $user, int $withinSeconds = self::RECENT_WINDOW_SECONDS): ?self
    {
        return static::query()
            ->ofUser($user)
            ->inLast($withinSeconds)
            ->orderByDesc('played_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Fraction of the track this member actually sat through, which is the only thing
     * "completed" can mean when the device reports a skip mid-file.
     */
    public function progressRatio(): float
    {
        $duration = (int) $this->duration_ms;

        return $duration > 0 ? min(1.0, $this->played_ms / $duration) : 0.0;
    }
}
