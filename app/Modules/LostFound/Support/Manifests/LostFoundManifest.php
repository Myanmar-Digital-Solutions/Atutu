<?php

namespace App\Modules\LostFound\Support\Manifests;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\LocationResolver;
use App\Modules\Users\Models\User;

/**
 * Lost and found posts, claims and the reward held until handover.
 */
final class LostFoundManifest extends AbstractMiniAppModule
{
    protected string $slug = 'lost-found';

    protected string $name = 'Lost & Found';

    protected string $description = 'Report a lost item or return something you found, with a reward held until handover.';

    protected string $icon = 'search';

    protected string $color = '#9A3412';

    protected int $position = 39;

    protected string $module = 'LostFound';

    protected bool $financial = true;

    public function __construct(
        private readonly LocationResolver $locations,
        private readonly GeoService $geo,
    ) {}

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'lost-found', label: 'Lost & Found'),
            'post' => MiniAppLink::make('post', 'lost-found-post', ['post_id', 'id'], label: 'Lost & found item'),
            'claim' => MiniAppLink::make('claim', 'lost-found-claim', ['claim_id', 'post_id'], label: 'Claim'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('lost_found.', 'lost-found.claim', ['claim_id', 'post_id'], 'claim_id'),
            NotificationRoute::prefixed('lost_found.', 'lost-found.post', ['post_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'posts',
                'Lost and found',
                LostFoundPost::class,
                ['title', 'description', 'category', 'location_label'],
                'post',
                'title',
                ['post_id' => 'id'],
                'location_label',
                'open',
            ),
        ];
    }

    public function entities(): array
    {
        return ['lost_found.post', 'lost_found.claim'];
    }

    public function relatedApps(): array
    {
        return ['chat', 'wallet', 'moments'];
    }

    /**
     * Claims waiting on the member's own posts come first, then open nearby
     * posts worth searching — the two reasons to open this app mid-day.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $claims = LostFoundClaim::query()
            ->pending()
            ->whereHas('post', fn ($query) => $query->where('user_id', $user->id))
            ->count();

        if ($claims > 0) {
            return $this->entry($this->count($claims, 'claim').' to review', StatusTone::INFO, $claims);
        }

        $mine = LostFoundPost::query()
            ->where('user_id', $user->id)
            ->claimable()
            ->count();

        if ($mine > 0) {
            return $this->entry($this->count($mine, 'open post'), StatusTone::NEUTRAL);
        }

        $center = $this->locations->forUser($user);

        if (! $center->hasCoordinates()) {
            return null;
        }

        $bounds = $this->geo->boundingBox($center->latitude, $center->longitude, 10.0);

        $nearby = LostFoundPost::query()
            ->claimable()
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [$bounds['min_lat'], $bounds['max_lat']])
            ->whereBetween('longitude', [$bounds['min_lng'], $bounds['max_lng']])
            ->limit(300)
            ->get(['id', 'latitude', 'longitude'])
            ->filter(fn (LostFoundPost $post): bool => $this->geo->distanceKm(
                $center->latitude,
                $center->longitude,
                (float) $post->latitude,
                (float) $post->longitude,
            ) <= 10.0)
            ->count();

        return $nearby > 0
            ? $this->entry($this->count($nearby, 'open post').' nearby', StatusTone::INFO, $nearby)
            : null;
    }
}
