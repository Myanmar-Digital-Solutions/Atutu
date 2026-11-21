<?php

namespace App\Modules\Ads\Support\Manifests;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Banner campaigns bought against the wallet and reviewed before they run.
 */
final class AdvertiseManifest extends AbstractMiniAppModule
{
    protected string $slug = 'advertise';

    protected string $name = 'Advertise';

    protected string $description = 'Buy a 300x30 banner on Mini Apps.';

    protected string $icon = 'campaign';

    protected string $color = '#C2410C';

    protected int $position = 20;

    protected string $module = 'Ads';

    protected bool $financial = true;

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'advertise', label: 'Advertise'),
            'campaign' => MiniAppLink::make('campaign', 'ad', ['ad_id', 'status', 'refunded'], label: 'Campaign'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('ad.', 'advertise.campaign', ['ad_id', 'status', 'refunded']),
        ];
    }

    public function entities(): array
    {
        return ['ad.campaign'];
    }

    public function relatedApps(): array
    {
        return ['businesses', 'wallet', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $live = AdCampaign::query()
            ->where('user_id', $user->id)
            ->where('status', AdCampaign::STATUS_ACTIVE)
            ->count();

        if ($live > 0) {
            return $this->entry($this->count($live, 'ad').' live', StatusTone::NEUTRAL);
        }

        $pending = AdCampaign::query()
            ->where('user_id', $user->id)
            ->where('status', AdCampaign::STATUS_PENDING)
            ->count();

        return $pending > 0
            ? $this->entry($this->count($pending, 'ad').' in review', StatusTone::INFO)
            : null;
    }
}
