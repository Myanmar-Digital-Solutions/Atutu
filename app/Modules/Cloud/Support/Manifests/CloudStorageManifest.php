<?php

namespace App\Modules\Cloud\Support\Manifests;

use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Cloud\Support\CloudBytes;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * The paid locker: a member's own bytes, kept on Atutu instead of on one handset.
 *
 * The tile line is the allowance, because that is the only number a member can act on
 * before they open the app — the figure that tells them a gigabyte is cheap right now
 * and the one that tells them they are holding more than they pay for.
 */
final class CloudStorageManifest extends AbstractMiniAppModule
{
    protected string $slug = 'cloud-storage';

    protected string $name = 'Cloud storage';

    protected string $description = 'Keep 1 GB free and buy the rest by the gigabyte, month by month.';

    protected string $icon = 'cloud';

    protected string $color = '#155E75';

    protected int $position = 55;

    protected string $module = 'Cloud';

    protected bool $financial = true;

    public function consumes(): array
    {
        return ['wallet.charge', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'cloud-storage', label: 'My locker'),
            'files' => MiniAppLink::make('files', 'cloud-storage', ['tab'], label: 'Files'),
            'trash' => MiniAppLink::make('trash', 'cloud-storage', [], 'Trash', ['tab' => 'trash']),
            'buy' => MiniAppLink::make('buy', 'cloud-buy', label: 'Buy space'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('cloud.', 'cloud-storage.home'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['cloud.file', 'cloud.folder', 'cloud.subscription'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['wallet', 'grabit', 'doc-scanner', 'moments', 'chat'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $quota = app(CloudQuotaService::class);

        if (! $quota->enabled()) {
            return null;
        }

        $status = $quota->status($user);

        if ($status['allowance_bytes'] <= 0 && $status['used_bytes'] <= 0) {
            return $this->entry('No locker yet', StatusTone::NEUTRAL);
        }

        if ($status['over']) {
            return $this->entry(
                CloudBytes::format($status['used_bytes'] - $status['allowance_bytes']).' over allowance',
                StatusTone::WARNING,
            );
        }

        return $this->entry(
            CloudBytes::format($status['used_bytes']).' of '.CloudBytes::format($status['allowance_bytes']).' used',
            $status['free_bytes'] < CloudBytes::MB * 128 ? StatusTone::INFO : StatusTone::NEUTRAL,
        );
    }
}
