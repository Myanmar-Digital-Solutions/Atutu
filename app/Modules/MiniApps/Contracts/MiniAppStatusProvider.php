<?php

namespace App\Modules\MiniApps\Contracts;

use App\Modules\Users\Models\User;

/**
 * The one-line summary a mini app shows under its launcher tile.
 *
 * Owning modules implement this and point their manifest at it, so the launcher
 * never imports another module's models to draw a home screen. Returning null
 * means there is nothing to act on and the tile renders without a status line.
 */
interface MiniAppStatusProvider
{
    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function forUser(User $user): ?array;
}
