<?php

namespace App\Modules\Shorts\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Users\Models\User;

/**
 * The vertical clip feed, and the door a creator publishes through.
 *
 * Clips stay inside Atutu: the audience rule is enforced on every byte, so a shared
 * link invites a viewer to the app instead of leaking a file that was meant for
 * followers only.
 */
final class ShortsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'shorts';

    protected string $name = 'Shorts';

    protected string $description = 'Watch and publish vertical clips from Atutu creators.';

    protected string $icon = 'shorts';

    protected string $color = '#DB2777';

    protected int $position = 44;

    protected string $module = 'Shorts';

    public function provides(): array
    {
        return ['shorts.top'];
    }

    public function consumes(): array
    {
        return ['chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'shorts', label: 'Shorts'),
            'short' => MiniAppLink::make('short', 'shorts', ['short_id', 'id'], label: 'Short'),
            'topic' => MiniAppLink::make('topic', 'shorts', ['topic'], label: 'Topic', defaults: ['rail' => 'topic']),
            'creator' => MiniAppLink::make('creator', 'short-creator', ['user_id'], label: 'Creator'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('short.', 'shorts.short', ['short_id'], requires: 'short_id'),
            NotificationRoute::for('short.follow', 'shorts.creator', ['user_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'clips',
                'Shorts',
                Short::class,
                ['caption', 'topic'],
                'short',
                'caption',
                ['short_id' => 'id'],
                'topic',
                'searchable',
            ),
        ];
    }

    public function entities(): array
    {
        return ['short.clip'];
    }

    public function relatedApps(): array
    {
        return ['moments', 'live', 'awards', 'marketplace'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $fresh = Short::query()
            ->searchable()
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($fresh) {
            return $this->entry('New clips today', StatusTone::INFO);
        }

        $waiting = ShortFollow::query()
            ->where('follower_id', $user->id)
            ->where('created_at', '>=', now()->subWeek())
            ->exists();

        return $waiting ? $this->entry('Creators you follow are posting', StatusTone::INFO) : null;
    }
}
