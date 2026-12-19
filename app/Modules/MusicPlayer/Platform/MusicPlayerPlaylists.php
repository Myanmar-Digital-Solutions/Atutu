<?php

namespace App\Modules\MusicPlayer\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use Illuminate\Validation\Rule;

/**
 * The lists a member has built, for another app that wants to show or link them.
 *
 * A chat composer offering "share a playlist", a Moments post attaching one, the launcher's own
 * tile: all three need the same short answer, and none of them should have to import this
 * module's models to get it.
 *
 * Only two things are ever listed — the caller's own lists, and lists their owner marked public.
 * A private playlist is a draft of something personal, and the whole reason `is_public` exists is
 * to be the line between "mine" and "yours to show". So a request for somebody else's library is
 * answered with their published lists, never with their private ones, whatever the caller asks.
 */
final class MusicPlayerPlaylists implements CapabilityHandler
{
    public function capability(): string
    {
        return 'music-player.playlists';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', 'string', Rule::in(['mine', 'public'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if ($actor === null) {
            return CapabilityResult::denied('music-player.playlists needs a signed-in member.');
        }

        $limit = $request->int('limit', 5) ?? 5;
        $subject = $request->int('user_id') ?? (int) $actor->id;
        $askingForSelf = $subject === (int) $actor->id;
        $scope = $askingForSelf ? ($request->string('scope') ?? 'mine') : 'public';

        $query = $scope === 'public'
            ? MusicPlaylist::query()->public()->orderByDesc('updated_at')
            : MusicPlaylist::query()->ownedBy($actor)->inLibraryOrder();

        $rows = $query->limit($limit)->get()->map(static fn (MusicPlaylist $playlist): array => [
            'playlist_id' => (int) $playlist->id,
            'name' => (string) $playlist->name,
            'description' => $playlist->description,
            'cover_color' => $playlist->cover_color,
            'kind' => (string) $playlist->kind,
            'is_public' => (bool) $playlist->is_public,
            'track_count' => (int) $playlist->track_count,
            'duration_ms' => (int) $playlist->duration_ms,
            'duration_label' => MusicPlaylist::formatDuration((int) $playlist->duration_ms),
            'play_count' => (int) $playlist->play_count,
            'updated_at' => $playlist->updated_at?->toIso8601String(),
        ])->all();

        return CapabilityResult::ok(
            ['playlists' => $rows, 'scope' => $scope, 'total' => count($rows)],
            $rows === []
                ? ($askingForSelf
                    ? 'This member has not built a playlist yet.'
                    : 'That member has no published playlists.')
                : count($rows).' playlist(s) on offer.',
        );
    }
}
