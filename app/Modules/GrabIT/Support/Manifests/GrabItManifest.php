<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support\Manifests;

use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Paste a link, keep the file.
 *
 * The tile is the queue: a member comes back to this app only when something is
 * downloading or finished, so the badge counts live rows rather than history. Nothing
 * in the manifest promises a screen the platform cannot serve — every link below is a
 * route the member API answers, and the bytes move in the background pump rather than
 * anywhere the client is waiting.
 */
final class GrabItManifest extends AbstractMiniAppModule
{
    protected string $slug = 'grabit';

    protected string $name = 'GrabIT';

    protected string $description = 'Paste a link, choose a size, and keep the video or the sound on your device.';

    protected string $icon = 'download';

    protected string $color = '#4F46E5';

    protected int $position = 49;

    protected string $module = 'GrabIT';

    /**
     * The engine is a background pump on the server and a download manager on the
     * phone, so the screens are compiled with the app rather than fetched.
     */
    protected string $delivery = BundleTier::NATIVE;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'grabit', label: 'GrabIT'),
            'queue' => MiniAppLink::make('queue', 'grabit-queue', label: 'Downloads'),
            'link' => MiniAppLink::make('link', 'grabit-link', ['id', 'link_id'], label: 'Link'),
            'grab' => MiniAppLink::make('grab', 'grabit-grab', ['id', 'grab_id'], label: 'Download'),
            'search' => MiniAppLink::make('search', 'grabit-search', label: 'Search'),
            'settings' => MiniAppLink::make('settings', 'grabit-settings', label: 'Settings'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            // A finished file is worth opening; a failure is worth reading. Both travel
            // with the queue row's id, which is the only thing the client needs to show.
            NotificationRoute::for('grabit.done', 'grabit.grab', ['grabit_id']),
            NotificationRoute::for('grabit.failed', 'grabit.queue', ['grabit_id']),
            NotificationRoute::for('grabit.queued', 'grabit.queue', ['grabit_id']),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['grabit.link', 'grabit.grab'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['music', 'shorts', 'cinema', 'live'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $running = GrabitGrab::query()
            ->where('user_id', $user->id)
            ->whereIn('status', GrabitGrab::LIVE_STATUSES)
            ->count();

        if ($running > 0) {
            return $this->entry($running.' downloading', StatusTone::INFO);
        }

        $kept = GrabitGrab::query()
            ->where('user_id', $user->id)
            ->where('status', GrabitGrab::STATUS_DONE)
            ->whereNull('purged_at')
            ->count();

        if ($kept > 0) {
            return $this->entry($kept.' ready', StatusTone::POSITIVE);
        }

        $pasted = GrabitLink::query()->where('user_id', $user->id)->count();

        return $pasted > 0
            ? $this->entry($this->number($pasted).' links', StatusTone::NEUTRAL)
            : null;
    }
}
