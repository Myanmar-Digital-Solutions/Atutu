<?php

namespace App\Modules\Moments\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Moments\Models\Moment;
use App\Modules\Users\Models\User;

/**
 * The social feed mini apps post into.
 */
final class MomentsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'moments';

    protected string $name = 'Moments';

    protected string $description = 'Share photos and updates with your friends.';

    protected string $icon = 'image';

    protected string $color = '#EC4899';

    protected int $position = 37;

    protected string $module = 'Moments';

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
            'home' => MiniAppLink::make('home', 'moments', label: 'Moments'),
            'moment' => MiniAppLink::make('moment', 'moment', ['moment_id', 'comment_id'], label: 'Moment'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('moment.', 'moments.moment', ['moment_id', 'comment_id']),
        ];
    }

    public function entities(): array
    {
        return ['moment.post'];
    }

    public function relatedApps(): array
    {
        return ['chat', 'lost-found', 'donation'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Moment::query()
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->orWhere('visibility', 'public'))
            ->count();

        return $count > 0 ? $this->entry($count.' new today', StatusTone::INFO) : null;
    }
}
