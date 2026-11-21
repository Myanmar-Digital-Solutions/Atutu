<?php

namespace App\Modules\Donations\Support\Manifests;

use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Causes a member can give to, once or on a plan.
 */
final class DonationManifest extends AbstractMiniAppModule
{
    protected string $slug = 'donation';

    protected string $name = 'Donations';

    protected string $description = 'Support causes and communities.';

    protected string $icon = 'volunteer_activism';

    protected string $color = '#15803D';

    protected int $position = 15;

    protected string $module = 'Donations';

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
            'home' => MiniAppLink::make('home', 'donations', label: 'Donations'),
            'detail' => MiniAppLink::make('detail', 'donation', [
                'campaign_id',
                'donation_id',
                'plan_id',
                'update_id',
                'status',
            ], label: 'Donation'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('donation.', 'donation.detail', [
                'campaign_id',
                'donation_id',
                'plan_id',
                'update_id',
                'status',
            ]),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'campaigns',
                'Causes',
                DonationCampaign::class,
                ['title', 'organization', 'category', 'description'],
                'detail',
                'title',
                ['campaign_id' => 'id'],
                'organization',
                'visible',
            ),
        ];
    }

    public function entities(): array
    {
        return ['donation.campaign', 'donation.donation'];
    }

    public function relatedApps(): array
    {
        return ['wallet', 'moments', 'rewards'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = DonationCampaign::query()->visible()->count();

        return $count > 0 ? $this->entry($this->count($count, 'cause'), StatusTone::NEUTRAL) : null;
    }
}
