<?php

namespace App\Modules\MusicPlayer\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\MusicPlayer\Models\MusicPlay;
use App\Modules\MusicPlayer\Models\MusicPlaylist;

/**
 * What this member was listening to a moment ago, for the surfaces that show a now-playing chip.
 *
 * The window is the honest part. A phone does not report a stopped queue — it simply stops
 * reporting — so the only defensible reading of "now playing" is "the most recent listen, and
 * only if it is fresh". Past ten minutes the card would be asserting that someone is listening
 * when all it knows is that they were, so this says `playing => false` and names the last thing
 * it actually saw, leaving the caller to decide whether a stale line is worth drawing.
 *
 * Nothing is invented when there is nothing to report. No placeholder track, no first row of a
 * playlist dressed up as current, no "Unknown title": an empty answer with a plain sentence
 * beside it is what a member who has not played anything in this app deserves.
 *
 * Answered about the caller only. This module has no "share what I listen to" switch in its
 * schema, and until there is one, reporting a third party's listening habits to another app would
 * publish something nobody agreed to publish. That consent flag is the change that would let this
 * handler take a `user_id`; guessing on the member's behalf is not.
 */
final class MusicPlayerNowPlaying implements CapabilityHandler
{
    public function capability(): string
    {
        return 'music-player.now_playing';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'within_seconds' => ['nullable', 'integer', 'min:60', 'max:3600'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if ($actor === null) {
            return CapabilityResult::denied('music-player.now_playing needs a signed-in member.');
        }

        $window = $request->int('within_seconds', MusicPlay::RECENT_WINDOW_SECONDS) ?? MusicPlay::RECENT_WINDOW_SECONDS;
        $latest = MusicPlay::query()->ofUser($actor)->orderByDesc('played_at')->orderByDesc('id')->first();

        if ($latest === null) {
            return CapabilityResult::ok([
                'playing' => false,
                'now_playing' => null,
                'last_play' => null,
                'within_seconds' => $window,
            ], 'This member has not played anything in Music Player.');
        }

        $fresh = $latest->played_at !== null && $latest->played_at->gte(now()->subSeconds($window));
        $playlist = $latest->playlist_id === null
            ? null
            : MusicPlaylist::query()->find($latest->playlist_id);

        return CapabilityResult::ok([
            'playing' => $fresh,
            'now_playing' => $fresh ? $this->row($latest, $playlist) : null,
            'last_play' => $this->row($latest, $playlist),
            'within_seconds' => $window,
            'stale_seconds' => $latest->played_at === null ? null : max(0, now()->diffInSeconds($latest->played_at, true)),
        ], $fresh
            ? 'Playing: '.$this->caption($latest)
            : 'Nothing played in the last '.round($window / 60).' minutes; the listen above is older than that.');
    }

    /**
     * One line for a chip. An unnamed artist is left out of the sentence rather than written as
     * "Unknown artist", because that is what the member's tags said, not what the track is.
     */
    private function caption(MusicPlay $play): string
    {
        $artist = trim((string) $play->artist);

        return $artist === '' ? (string) $play->title : (string) $play->title.' — '.$artist;
    }

    /**
     * The track as the ledger holds it. A null playlist simply means the member played from the
     * library rather than from a list — the list may even have been deleted since — so the link
     * params are omitted instead of pointing at something that is not there.
     *
     * @return array<string, mixed>
     */
    private function row(MusicPlay $play, ?MusicPlaylist $playlist): array
    {
        return [
            'play_id' => (int) $play->id,
            'title' => (string) $play->title,
            'artist' => $play->artist,
            'album' => $play->album,
            'file_key' => $play->file_key,
            'duration_ms' => (int) $play->duration_ms,
            'played_ms' => (int) $play->played_ms,
            'progress' => $play->progressRatio(),
            'completed' => (bool) $play->completed,
            'source' => (string) $play->source,
            'playlist_id' => $playlist === null ? null : (int) $playlist->id,
            'playlist_name' => $playlist === null ? null : (string) $playlist->name,
            'played_at' => $play->played_at?->toIso8601String(),
        ];
    }
}
