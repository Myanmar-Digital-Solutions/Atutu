<?php

namespace App\Modules\MusicPlayer\Services;

use App\Modules\MiniApps\Contracts\MiniAppStatusProvider;
use App\Modules\MiniApps\Support\BuildsTileStatus;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\Users\Models\User;

/**
 * The line under the Music Player tile: how many lists this member has built.
 *
 * A player whose library is empty has nothing to show anybody, so this returns null and the
 * launcher draws a bare tile rather than a zero. There is no badge here because nothing in
 * this module can be overdue — the module holds no messages, no deliveries and no money, and
 * inventing an attention signal for a library count would train the member to ignore the
 * badge on the apps that genuinely have one.
 *
 * The wording deliberately matches `MusicPlayerManifest::statusFor()` character for
 * character. That method answers the tile today and this class is the collaborator the
 * manifest points at for richer reads; two paths that produce different labels for the same
 * member would look like a bug in the launcher, whichever one ran.
 */
class MusicPlayerTileStatus implements MiniAppStatusProvider
{
    use BuildsTileStatus;

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function forUser(User $user): ?array
    {
        $playlists = MusicPlaylist::query()->ownedBy($user)->count();

        if ($playlists === 0) {
            return null;
        }

        return $this->entry($this->count($playlists, 'playlist'), StatusTone::NEUTRAL);
    }
}
