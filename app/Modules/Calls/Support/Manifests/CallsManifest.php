<?php

namespace App\Modules\Calls\Support\Manifests;

use App\Modules\Calls\Models\Call;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Voice and video calls inside a conversation.
 */
final class CallsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'calls';

    protected string $name = 'Calls';

    protected string $description = 'Voice and video calls with your contacts.';

    protected string $icon = 'smartphone';

    protected string $color = '#3390EC';

    protected int $position = 59;

    protected string $module = 'Calls';

    protected bool $tile = false;

    public function consumes(): array
    {
        return ['chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'call', label: 'Calls'),
            'call' => MiniAppLink::make('call', 'call', ['call_id', 'conversation_id', 'media', 'call_type'], label: 'Call'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('call', 'calls.call', ['call_id', 'conversation_id', 'media', 'call_type']),
        ];
    }

    public function entities(): array
    {
        return ['call.session'];
    }

    public function relatedApps(): array
    {
        return ['chat', 'notifications'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $live = Call::query()
            ->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])
            ->where(function ($query) use ($user): void {
                $query->where('caller_id', $user->id)->orWhere('callee_id', $user->id);
            })
            ->count();

        if ($live === 0) {
            return null;
        }

        return $this->entry($this->count($live, 'active call'), StatusTone::ACTIVE, $live);
    }
}
