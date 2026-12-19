<?php

namespace App\Modules\MusicPlayer\Services;

use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use App\Modules\MusicPlayer\Models\MusicPlay;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only writer of a playlist's derived columns, and the only place a play is recorded.
 *
 * A playlist row carries `track_count`, `duration_ms` and `play_count` that no member
 * typed. If every controller that touches tracks also recalculated them, the numbers would
 * drift the first time someone wrote the table from a new route — and a library that shows
 * "12 tracks · 48 min" over a list of nine rows is a library nobody trusts. So every
 * mutation here finishes by recomputing from the rows that actually exist, and nothing else
 * is allowed to write those columns.
 *
 * Positions are kept contiguous from 1 for the same reason. A gap would be harmless to read
 * but makes "move to the top" ambiguous, so an insert shifts its neighbours and a delete
 * closes the row, always in one transaction with the recompute.
 *
 * The client identifies a track by `file_key` — a hash of title, artist and length that
 * survives a re-scan when the URI does not. A batch that replays an already-listed key is
 * skipped rather than duplicated, because a sync retrying after a lost response is normal
 * and a playlist that doubles on retry is not.
 */
class MusicPlaylistSync
{
    /** A device clock ahead of the server by more than this is skew, not the future. */
    private const FUTURE_TOLERANCE_SECONDS = 600;

    public function __construct(private readonly PlatformEventBus $events) {}

    /**
     * Queue tracks onto the end of a list, or from `$atPosition` onwards.
     *
     * @param  list<array<string, mixed>>  $rows  Track payloads in the member's own order.
     * @return array{added: int, skipped: int, capped: bool, tracks: list<MusicPlaylistTrack>}
     */
    public function appendTracks(MusicPlaylist $playlist, array $rows, ?int $atPosition = null): array
    {
        $listed = $playlist->tracks()->pluck('file_key')->map(
            static fn (?string $key): string => (string) $key
        )->all();

        $fresh = [];
        $seen = $listed;

        foreach ($rows as $row) {
            $key = trim((string) ($row['file_key'] ?? ''));

            // An empty key cannot be recognised as a repeat, so it is the one case where a
            // resend is let through rather than silently thrown away.
            if ($key !== '') {
                if (in_array($key, $seen, true)) {
                    continue;
                }

                $seen[] = $key;
            }

            $fresh[] = $row;
        }

        $room = max(0, MusicPlaylistTrack::MAX_TRACKS - (int) $playlist->track_count);
        $capped = count($fresh) > $room;

        if ($capped) {
            $fresh = array_slice($fresh, 0, $room);
        }

        if ($fresh === []) {
            return ['added' => 0, 'skipped' => count($rows), 'capped' => $capped, 'tracks' => []];
        }

        $created = DB::transaction(function () use ($playlist, $fresh, $atPosition): array {
            $start = $atPosition === null
                ? (int) $playlist->tracks()->max('position') + 1
                : max(1, $atPosition);

            if ($atPosition !== null) {
                $this->shiftFrom($playlist, $start, count($fresh));
            }

            $made = [];

            foreach ($fresh as $offset => $row) {
                $made[] = MusicPlaylistTrack::query()->create([
                    'playlist_id' => $playlist->id,
                    'position' => $start + $offset,
                    'title' => mb_substr(trim((string) ($row['title'] ?? '')), 0, 200),
                    'artist' => $this->text($row, 'artist'),
                    'album' => $this->text($row, 'album'),
                    'file_key' => mb_substr(trim((string) ($row['file_key'] ?? '')), 0, 64),
                    'uri' => $this->text($row, 'uri', 2048),
                    'duration_ms' => max(0, (int) ($row['duration_ms'] ?? 0)),
                    'source' => (string) ($row['source'] ?? MusicPlaylistTrack::SOURCE_DEVICE),
                    'meta' => $this->meta($row),
                ]);
            }

            $this->recount($playlist);

            return $made;
        });

        return [
            'added' => count($created),
            'skipped' => count($rows) - count($created),
            'capped' => $capped,
            'tracks' => $created,
        ];
    }

    /**
     * Take tracks out of a list and close the gap they left.
     *
     * Ids that are not in this playlist are ignored rather than answered with an error: the
     * caller asked for a state — "these are gone" — and retrying a delete that already
     * worked should read as success, not as a failure to undo.
     *
     * @param  list<int>  $trackIds
     */
    public function removeTracks(MusicPlaylist $playlist, array $trackIds): int
    {
        return DB::transaction(function () use ($playlist, $trackIds): int {
            $removed = $playlist->tracks()->whereIn('id', $trackIds)->delete();

            if ($removed > 0) {
                $this->renumber($playlist);
                $this->recount($playlist);
            }

            return $removed;
        });
    }

    /**
     * Rewrite a list's order from the complete sequence the member now sees.
     *
     * The payload must name every track exactly once. A partial order is refused rather
     * than guessed at, because "where do the ones you did not mention go" has no answer a
     * server should invent on the member's behalf.
     *
     * @param  list<int>  $orderedIds
     * @return array{ok: bool, error: string|null}
     */
    public function reorder(MusicPlaylist $playlist, array $orderedIds): array
    {
        $held = $playlist->tracks()->orderBy('position')->pluck('id')->map(
            static fn (int $id): int => $id
        )->all();

        $unique = array_values(array_unique($orderedIds));

        if (count($unique) !== count($orderedIds) || count($unique) !== count($held)
            || array_diff($unique, $held) !== [] || array_diff($held, $unique) !== []) {
            return [
                'ok' => false,
                'error' => 'The order must list every track in this playlist exactly once.',
            ];
        }

        if ($held === $orderedIds) {
            return ['ok' => true, 'error' => null];
        }

        DB::transaction(function () use ($playlist, $orderedIds): void {
            // `position` is unique per playlist, so writing the new order straight in would
            // offer the index a value another row still holds. Everything being reordered is
            // parked above the list first, then dropped into its final slot.
            $park = MusicPlaylistTrack::MAX_TRACKS;

            foreach ($orderedIds as $index => $id) {
                MusicPlaylistTrack::query()
                    ->where('playlist_id', $playlist->id)
                    ->whereKey($id)
                    ->update(['position' => $park + 1 + $index]);
            }

            foreach ($orderedIds as $index => $id) {
                MusicPlaylistTrack::query()
                    ->where('playlist_id', $playlist->id)
                    ->whereKey($id)
                    ->update(['position' => $index + 1]);
            }

            $this->recount($playlist);
        });

        return ['ok' => true, 'error' => null];
    }

    /**
     * One listen, added to the ledger.
     *
     * `played_ms` is clamped between zero and the track's own length: a handset that reports
     * 250 seconds on a 180-second file has counted a buffer, and a negative value would
     * subtract from the member's history. Nothing else is adjusted — a listen abandoned after
     * nine seconds stays a nine-second listen, because that is what happened.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPlay(User $user, array $data, ?MusicPlaylist $playlist = null): MusicPlay
    {
        $duration = max(0, (int) ($data['duration_ms'] ?? 0));
        $played = (int) ($data['played_ms'] ?? 0);
        $played = $played < 0 ? 0 : ($duration > 0 ? min($played, $duration) : $played);
        $listed = $playlist ?? $this->ownedPlaylist($user, $data['playlist_id'] ?? null);

        $play = DB::transaction(function () use ($user, $data, $duration, $played, $listed): MusicPlay {
            $play = MusicPlay::query()->create([
                'user_id' => $user->id,
                'playlist_id' => $listed?->id,
                'title' => mb_substr(trim((string) ($data['title'] ?? '')), 0, 200),
                'artist' => $this->text($data, 'artist'),
                'album' => $this->text($data, 'album'),
                'file_key' => $this->text($data, 'file_key', 64),
                'duration_ms' => $duration,
                'played_ms' => $played,
                'completed' => array_key_exists('completed', $data)
                    ? (bool) $data['completed']
                    : ($duration > 0 && $played >= $duration),
                'source' => (string) ($data['source'] ?? MusicPlay::SOURCE_DEVICE),
                'device_id' => $this->text($data, 'device_id', 64),
                'played_at' => $this->timestamp($data['played_at'] ?? null),
            ]);

            if ($listed !== null) {
                $this->recount($listed);
            }

            return $play;
        });

        $this->announce('music-player.track.played', [
            'play_id' => (int) $play->id,
            'user_id' => (int) $user->id,
            'playlist_id' => $play->playlist_id === null ? null : (int) $play->playlist_id,
            'title' => $play->title,
            'artist' => $play->artist,
            'file_key' => $play->file_key,
            'duration_ms' => (int) $play->duration_ms,
            'played_ms' => (int) $play->played_ms,
            'completed' => (bool) $play->completed,
            'source' => $play->source,
            'played_at' => $play->played_at?->toIso8601String(),
        ], $user);

        return $play;
    }

    /**
     * Say the list is shared, and only when it genuinely just became visible.
     *
     * The manifest promises `music-player.playlist.shared`, and whatever listens is entitled
     * to hear it once per real change — not on every save of a list that was already public,
     * which would put the same notification in front of the member twice a session.
     */
    public function announceSharing(MusicPlaylist $playlist, User $actor): void
    {
        $this->announce('music-player.playlist.shared', [
            'playlist_id' => (int) $playlist->id,
            'owner_id' => (int) $playlist->user_id,
            'name' => $playlist->name,
            'description' => $playlist->description,
            'track_count' => (int) $playlist->track_count,
            'duration_ms' => (int) $playlist->duration_ms,
        ], $actor);
    }

    /**
     * Recompute the derived columns from the rows that exist.
     *
     * Every track-mutating path ends here, which is what keeps the numbers honest: the
     * totals are read off `music_playlist_tracks` and `music_plays`, never nudged by a delta
     * that a concurrent write could skew.
     */
    public function recount(MusicPlaylist $playlist): MusicPlaylist
    {
        $tracks = $playlist->tracks();

        $playlist->forceFill([
            'track_count' => (int) $tracks->count(),
            'duration_ms' => (int) $tracks->sum('duration_ms'),
            'play_count' => (int) $playlist->plays()->count(),
        ])->save();

        $playlist->unsetRelation('tracks');

        return $playlist;
    }

    /**
     * How often this member actually heard each of these tracks, from the ledger.
     *
     * Answered in one grouped query rather than per row, because a two-hundred-track list
     * opened on a phone would otherwise spend two hundred round trips showing a number nobody
     * checked. Keys are `file_key`s the member has genuinely played; anything absent is not
     * "never played" as far as this module is concerned — the device may hold listens it has not
     * synced — so callers must leave the field null instead of writing a zero.
     *
     * @param  list<string>  $fileKeys
     * @return array<string, array{plays: int, last_played_at: string|null}>
     */
    public function playStats(User $viewer, array $fileKeys): array
    {
        $keys = array_values(array_unique(array_filter($fileKeys, static fn (?string $key): bool => is_string($key) && $key !== '')));

        if ($keys === []) {
            return [];
        }

        return MusicPlay::query()
            ->ofUser($viewer)
            ->whereIn('file_key', $keys)
            ->groupBy('file_key')
            ->get([
                'file_key',
                DB::raw('count(*) as plays'),
                DB::raw('max(played_at) as last_played_at'),
            ])
            ->mapWithKeys(function (MusicPlay $row): array {
                $last = $row->getAttribute('last_played_at');

                return [(string) $row->file_key => [
                    'plays' => (int) $row->getAttribute('plays'),
                    'last_played_at' => $last === null ? null : Carbon::parse($last)->toIso8601String(),
                ]];
            })
            ->all();
    }

    /**
     * Move every track at or after `$from` up by `$count` slots, highest first so the unique
     * (playlist_id, position) index is never offered one value twice in the same pass.
     *
     * Read off the table rather than the relation, because `tracks()` orders ascending and an
     * appended orderByDesc cannot undo it — that order would move a row onto the slot still
     * occupied below it and fail the index.
     */
    private function shiftFrom(MusicPlaylist $playlist, int $from, int $count): void
    {
        $rows = MusicPlaylistTrack::query()
            ->where('playlist_id', $playlist->getKey())
            ->where('position', '>=', $from)
            ->orderByDesc('position')
            ->get();

        foreach ($rows as $row) {
            $row->forceFill(['position' => (int) $row->position + $count])->save();
        }
    }

    /**
     * Close the gaps a delete leaves: positions become 1..n in the order they already had.
     */
    private function renumber(MusicPlaylist $playlist): void
    {
        foreach ($playlist->tracks()->orderBy('position')->get() as $index => $row) {
            $row->forceFill(['position' => $index + 1])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function text(array $row, string $key, int $limit = 200): ?string
    {
        $value = $row[$key] ?? null;

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $limit);
    }

    /**
     * Whatever the member's tags hold that this module has no column for — year, genre,
     * track number, bitrate. Kept whole so the phone can show an album year it never asked
     * the server about, and so a future column has real values to backfill from instead of
     * a re-scan.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function meta(array $row): ?array
    {
        $known = ['file_key', 'title', 'artist', 'album', 'uri', 'duration_ms', 'source', 'position', 'meta'];
        $extra = array_diff_key($row, array_flip($known));

        if (isset($row['meta']) && is_array($row['meta'])) {
            $extra = array_merge($extra, $row['meta']);
        }

        return $extra === [] ? null : $extra;
    }

    /**
     * A play may name a list the member owns. Naming somebody else's — or one that is gone —
     * is recorded as an unlisted listen rather than attributed to a stranger's row.
     */
    private function ownedPlaylist(User $user, mixed $playlistId): ?MusicPlaylist
    {
        if (! is_numeric($playlistId)) {
            return null;
        }

        return MusicPlaylist::query()->ownedBy($user)->find((int) $playlistId);
    }

    /**
     * When the member says they heard it. A device whose clock runs ahead would otherwise
     * park the listen in a future day of the history screen, so it lands on today instead.
     */
    private function timestamp(mixed $value): Carbon
    {
        $ceiling = now()->addSeconds(self::FUTURE_TOLERANCE_SECONDS);

        if (is_numeric($value)) {
            $at = Carbon::createFromTimestamp((int) $value);

            return $at->gt($ceiling) ? now() : $at;
        }

        if (! is_string($value) || trim($value) === '') {
            return now();
        }

        try {
            $at = Carbon::parse($value);
        } catch (Throwable) {
            return now();
        }

        return $at->gt($ceiling) ? now() : $at;
    }

    /**
     * Publishing is a side effect, not the point of the request: a broken listener must not
     * cost the member the play they just reported.
     *
     * @param  array<string, mixed>  $payload
     */
    private function announce(string $name, array $payload, User $actor): void
    {
        try {
            $this->events->publish($name, $payload, $actor, 'music-player');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
