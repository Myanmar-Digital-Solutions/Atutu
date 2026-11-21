<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Users\Models\User;

/**
 * One gate every Shorts endpoint shares: the feed rail, the player, the media
 * stream and the comment list all ask the same question, so a clip never leaks
 * through one door that another door closes.
 */
final class ShortAccess
{
    public function canView(Short $short, ?User $viewer): bool
    {
        if ($short->trashed()) {
            return false;
        }

        $isOwner = $viewer !== null && (int) $viewer->id === (int) $short->user_id;

        if ($isOwner) {
            return true;
        }

        if ($short->isHidden()) {
            return $viewer !== null && $viewer->isAdmin();
        }

        return match ($short->visibility) {
            Short::VISIBILITY_PUBLIC => true,
            Short::VISIBILITY_PRIVATE => false,
            Short::VISIBILITY_FOLLOWERS => $viewer !== null
                && ShortFollow::query()->between($viewer->id, (int) $short->user_id)->exists(),
            default => false,
        };
    }

    /**
     * Why a viewer was refused — the client shows this instead of a bare 403.
     */
    public function denialReason(Short $short, ?User $viewer): ?string
    {
        if ($this->canView($short, $viewer)) {
            return null;
        }

        if ($short->isHidden()) {
            return $viewer === null
                ? 'This short is unavailable.'
                : 'This short was removed by a moderator.';
        }

        if ($viewer === null) {
            return 'Sign in to watch this short.';
        }

        return match ($short->visibility) {
            Short::VISIBILITY_FOLLOWERS => 'Follow '.$short->creator?->displayName().' to watch this short.',
            default => 'This short is private.',
        };
    }

    public function assertVisible(Short $short, ?User $viewer): void
    {
        if (! $this->canView($short, $viewer)) {
            abort($viewer === null ? 401 : 403, $this->denialReason($short, $viewer) ?? 'Forbidden');
        }
    }
}
