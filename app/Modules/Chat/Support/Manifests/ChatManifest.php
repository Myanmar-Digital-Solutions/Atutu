<?php

namespace App\Modules\Chat\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;

/**
 * Conversations between members, businesses and drivers.
 *
 * Chat is not a launcher tile: other mini apps hand it their threads through
 * `chat.share`, and a job or delivery conversation is opened from their own
 * notification, which targets a chat link.
 */
final class ChatManifest extends AbstractMiniAppModule
{
    protected string $slug = 'chat';

    protected string $name = 'Chat';

    protected string $description = 'Messages with people, shops and drivers.';

    protected string $icon = 'users';

    protected string $color = '#3390EC';

    protected string $module = 'Chat';

    protected bool $tile = false;

    public function provides(): array
    {
        return ['chat.share'];
    }

    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'chat', label: 'Chats'),
            'thread' => MiniAppLink::make('thread', 'chat', ['conversation_id', 'message_id'], label: 'Conversation'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('message', 'chat.thread', ['conversation_id', 'message_id']),
        ];
    }

    public function entities(): array
    {
        return ['chat.conversation'];
    }

    public function relatedApps(): array
    {
        return ['calls', 'notifications', 'marketplace'];
    }
}
