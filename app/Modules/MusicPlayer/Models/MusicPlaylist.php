<?php

namespace App\Modules\MusicPlayer\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A list the member built on their phone, kept here so it outlives the phone.
 *
 * Two columns on this row are not the member's words: `track_count` and
 * `duration_ms` are recomputed from the tracks by {@see \App\Modules\MusicPlayer\Services\MusicPlaylistSync}
 * after every write, because a library that trusts a client's arithmetic inherits
 * its bugs. The player's screens sort on them, so one count query per list is the
 * price worth paying.
 *
 * `is_public` is the whole of the module's sharing model. A public playlist can be
 * read by a stranger through this API and can surface in cross-app search; nothing
 * about it is delivered, because Atutu holds no audio to deliver.
 */
class MusicPlaylist extends Model
{
    use SoftDeletes;

    /** The member placed each track themselves, which is what the player draws. */
    public const KIND_MANUAL = 'manual';

    /** A saved view of the listening ledger; the rule lives on the device. */
    public const KIND_SMART = 'smart';

    /** Restored from another handset, so its rows are matched by file key. */
    public const KIND_RESTORED = 'restored';

    /** @var list<string> */
    public const KINDS = [
        self::KIND_MANUAL,
        self::KIND_SMART,
        self::KIND_RESTORED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'description',
        'cover_color',
        'kind',
        'is_public',
        'track_count',
        'duration_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'track_count' => 'integer',
            'duration_ms' => 'integer',
            'play_count' => 'integer',
        ];
    }

    /**
     * @return HasMany<MusicPlaylistTrack, self>
     */
    public function tracks(): HasMany
    {
        return $this->hasMany(MusicPlaylistTrack::class, 'playlist_id')->orderBy('position');
    }

    /**
     * Every ledger row that names this list, oldest-safe: deleting a playlist
     * nulls these out rather than erasing what the member actually heard.
     *
     * @return HasMany<MusicPlay, self>
     */
    public function plays(): HasMany
    {
        return $this->hasMany(MusicPlay::class, 'playlist_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->owner();
    }

    /**
     * @param  Builder<MusicPlaylist>  $query
     * @return Builder<MusicPlaylist>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * @param  Builder<MusicPlaylist>  $query
     * @return Builder<MusicPlaylist>
     */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('is_public', true);
    }

    /**
     * What a viewer may read: their own lists, plus whatever anybody published.
     *
     * @param  Builder<MusicPlaylist>  $query
     * @return Builder<MusicPlaylist>
     */
    public function scopeVisibleTo(Builder $query, ?User $viewer): Builder
    {
        return $query->where(function (Builder $inner) use ($viewer): void {
            $inner->where('is_public', true);

            if ($viewer !== null) {
                $inner->orWhere('user_id', $viewer->id);
            }
        });
    }

    /**
     * The library's own order: what the member touched last.
     *
     * @param  Builder<MusicPlaylist>  $query
     * @return Builder<MusicPlaylist>
     */
    public function scopeInLibraryOrder(Builder $query): Builder
    {
        return $query->orderByDesc('updated_at')->orderByDesc('id');
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && (int) $this->user_id === (int) $user->id;
    }

    public function isPublic(): bool
    {
        return (bool) $this->is_public;
    }

    /**
     * Whether this viewer may read the list at all. A private list of somebody
     * else does not exist, which is why the API answers 404 rather than 403.
     */
    public function isVisibleTo(?User $viewer): bool
    {
        return $this->isOwnedBy($viewer) || $this->isPublic();
    }

    /**
     * The line a shelf shows under the name: "38 tracks · 2 hr 14 min".
     */
    public function summaryLine(): string
    {
        $count = (int) $this->track_count;

        return $count.' '.str($count === 1 ? 'track' : 'tracks')
            .' · '.self::formatDuration((int) $this->duration_ms);
    }

    /**
     * Milliseconds as a member reads them. Shared with the resources so a track
     * row and its list cannot disagree about what the same number looks like.
     */
    public static function formatDuration(int $milliseconds): string
    {
        $seconds = intdiv(max(0, $milliseconds), 1000);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? $hours.' hr '.$minutes.' min'
            : $minutes.' min '.($seconds % 60).' sec';
    }
}
