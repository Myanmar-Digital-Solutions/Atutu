<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * The city directory every place-based mini app reads from.
 */
final class BusinessesManifest extends AbstractMiniAppModule
{
    protected string $slug = 'businesses';

    protected string $name = 'Businesses';

    protected string $description = 'Shops and services across the city.';

    protected string $icon = 'business';

    protected string $color = '#0284C7';

    protected int $position = 7;

    protected string $module = 'MiniApps';

    public function provides(): array
    {
        return ['businesses.profile'];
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
            'home' => MiniAppLink::make('home', 'businesses', label: 'Businesses'),
            'business' => MiniAppLink::make('business', 'business', [
                'id',
                'vendor_id',
                'business_subscription_id',
                'business_addon_purchase_id',
            ], label: 'Business profile'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('business.', 'businesses.business', [
                'vendor_id',
                'business_subscription_id',
                'business_addon_purchase_id',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['mini_app.business'];
    }

    public function relatedApps(): array
    {
        return ['nearby', 'promotions', 'rewards'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Business::query()->active()->count();

        return $count > 0 ? $this->entry($this->count($count, 'place'), StatusTone::NEUTRAL) : null;
    }
}
