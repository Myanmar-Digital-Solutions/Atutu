<?php

namespace App\Modules\MusicPlayer\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a playlist — a description of audio, never the audio itself.
 *
 * Atutu has no media library for this module, so a row records what the member's phone
 * scanned: the title off the tag, the URI the player handed back, and a `file_key` that
 * stays the same when the URI does not. The URI is a hint the device may ignore (an app
 * reinstall changes it, a moved SD card invalidates it); the file key is how the list is
 * relinked on the next scan. That is why the title and artist are copied into this row
 * instead of being looked up from the device each time the library is drawn.
 *
 * `position` is contiguous from 1 and unique per playlist, so a reorder can be written as
 * a set of intended slots and a list read back without an ORDER BY fight with gaps.
 */
class MusicPlaylistTrack extends Model
{
    /** The member's own file, found by MediaStore on the handset. */
    public const SOURCE_DEVICE = 'device';

    /** A music product this member bought or was granted in the Shop. */
    public const SOURCE_SHOP = 'shop';

    /**
     * Mirrors MusicSource in the Flutter domain layer; anything else is rejected at the
     * door so a stray value cannot make a row unrenderable.
     *
     * @var list<string>
     */
    public const SOURCES = [
        self::SOURCE_DEVICE,
        self::SOURCE_SHOP,
    ];

    /** The highest position any list may hold; matches the client's hard cap. */
    public const MAX_TRACKS = 2000;

    /** @var list<string> */
    protected $fillable = [
        'playlist_id',
        'position',
        'title',
        'artist',
        'album',
        'file_key',
        'uri',
        'duration_ms',
        'source',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'duration_ms' => 'integer',
            'meta' => 'array',
        ];
    }

    /**
     * @return BelongsTo<MusicPlaylist, self>
     */
    public function playlist(): BelongsTo
    {
        return $this->belongsTo(MusicPlaylist::class, 'playlist_id');
    }

    /**
     * @param  Builder<MusicPlaylistTrack>  $query
     * @return Builder<MusicPlaylistTrack>
     */
    public function scopeInPlaylist(Builder $query, int $playlistId): Builder
    {
        return $query->where('playlist_id', $playlistId);
    }

    /**
     * The order the member built, as the player queues it.
     *
     * @param  Builder<MusicPlaylistTrack>  $query
     * @return Builder<MusicPlaylistTrack>
     */
    public function scopeInOrder(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    /**
     * A track's length is unknown until the device reads it, and an unknown length must
     * not silently be counted as zero seconds of a "2 hr" list.
     */
    public function hasKnownDuration(): bool
    {
        return (int) $this->duration_ms > 0;
    }
}
