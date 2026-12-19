<?php

namespace App\Modules\MusicPlayer\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Services\MusicPlayerTileStatus;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The member's own player: whatever is on their phone, plus what they bought.
 *
 * Atutu does not host the audio. The library is read off the device, the
 * equalizer runs on the device's own DSP, and the files never leave the phone —
 * so what this module owns is the part that only a server can keep: playlists and
 * listening history that survive changing phone, the shelf of tracks bought on
 * Music, and the answer to "what is this person listening to right now" for the
 * chat and Moments surfaces that show it.
 */
final class MusicPlayerManifest extends AbstractMiniAppModule
{
    protected string $slug = 'music-player';

    protected string $name = 'Music Player';

    protected string $description = 'Play the music on your phone with a five-band equalizer, and keep the playlists you build.';

    protected string $icon = 'tune';

    protected string $color = '#6D28D9';

    protected int $position = 51;

    protected string $module = 'MusicPlayer';

    protected ?string $status = MusicPlayerTileStatus::class;

    public function provides(): array
    {
        return ['music-player.playlists', 'music-player.now_playing'];
    }

    public function consumes(): array
    {
        return ['chat.share', 'rewards.award'];
    }

    /**
     * @return list<string>
     */
    public function publishes(): array
    {
        return ['music-player.playlist.shared', 'music-player.track.played'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'music-player', ['tab'], 'Library'),
            'playlists' => MiniAppLink::make('playlists', 'music-playlists', [], 'Playlists'),
            'playlist' => MiniAppLink::make('playlist', 'music-playlist', ['playlist', 'playlist_id'], 'Playlist'),
            'now-playing' => MiniAppLink::make('now-playing', 'music-now-playing', [], 'Now playing'),
            'equalizer' => MiniAppLink::make('equalizer', 'music-equalizer', ['preset'], 'Equalizer'),
            'folders' => MiniAppLink::make('folders', 'music-player', [], 'Folders', ['tab' => 'folders']),
            'history' => MiniAppLink::make('history', 'music-history', [], 'Recently played'),
            'search' => MiniAppLink::make('search', 'music-search', ['q'], 'Search'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('music-playlist-shared', 'music-player.playlist', ['playlist_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            // Cross-app search has no viewer scope of its own, so only the
            // playlists their owner published may surface here.
            MiniAppSearch::make(
                'playlists',
                'Playlists',
                MusicPlaylist::class,
                ['name', 'description'],
                'playlist',
                'name',
                ['playlist_id' => 'id'],
                'description',
                where: static fn (Builder $query): Builder => $query->where('is_public', true),
            ),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['music-player.playlist', 'music-player.play'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['music', 'shop', 'chat', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $playlists = MusicPlaylist::query()->where('user_id', $user->id)->count();

        if ($playlists === 0) {
            return null;
        }

        return $this->entry($this->count($playlists, 'playlist'), StatusTone::NEUTRAL);
    }
}
