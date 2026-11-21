<?php

namespace App\Modules\Notifications\Support;

use App\Modules\MiniApps\Platform\DeepLinkResolver;
use App\Modules\Notifications\Models\UserNotification;

/**
 * Maps a stored notification to the app screen that should open when the
 * recipient taps it, so clients keep no type-to-screen table of their own.
 *
 * The table itself now lives in the mini app manifests: each app declares the
 * notification types it emits and the link each one opens, and this class is the
 * stable entry point callers have always used.
 */
final class NotificationTarget
{
    /**
     * @return array{screen: string, params: array<string, mixed>}
     */
    public static function for(UserNotification $notification): array
    {
        return self::forType(
            (string) $notification->type,
            is_array($notification->data) ? $notification->data : [],
        );
    }

    /**
     * Resolve a screen from the type and payload alone, for integration events
     * that are pushed before (or without) an inbox row.
     *
     * @param  array<string, mixed>  $data
     * @return array{screen: string, params: array<string, mixed>}
     */
    public static function forType(string $type, array $data = []): array
    {
        return app(DeepLinkResolver::class)->notificationTarget($type, $data);
    }
}
