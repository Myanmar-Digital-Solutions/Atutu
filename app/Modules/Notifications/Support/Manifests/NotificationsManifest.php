<?php

namespace App\Modules\Notifications\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;

/**
 * The inbox every mini app writes to.
 *
 * Sending goes through `notifications.send` so one place owns quiet hours, channels and the
 * deep link a tap resolves to, and this app is the fallback target whenever a type has
 * no route of its own.
 */
final class NotificationsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'notifications';

    protected string $name = 'Notifications';

    protected string $description = 'Everything the platform sent you.';

    protected string $icon = 'notifications_active';

    protected string $color = '#3390EC';

    protected string $module = 'Notifications';

    protected bool $tile = false;

    public function provides(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'notifications', label: 'Notifications'),
            'thread' => MiniAppLink::make('thread', 'notifications', ['notification_id'], label: 'Notification'),
        ];
    }

    public function entities(): array
    {
        return ['notification.inbox'];
    }
}
