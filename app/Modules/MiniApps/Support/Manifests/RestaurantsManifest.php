<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Restaurants tile over the shared business directory, filtered to food.
 */
final class RestaurantsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'restaurants';

    protected string $name = 'Restaurants';

    protected string $description = 'Find great food around you.';

    protected string $icon = 'restaurant';

    protected string $color = '#EA580C';

    protected int $position = 4;

    protected string $module = 'MiniApps';

    public function consumes(): array
    {
        return ['wallet.charge', 'chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'restaurants', label: 'Restaurants'),
            'business' => MiniAppLink::make('business', 'business', ['id', 'business_id', 'vendor_id'], label: 'Restaurant'),
        ];
    }

    public function entities(): array
    {
        return ['mini_app.business'];
    }

    public function relatedApps(): array
    {
        return ['dining', 'promotions', 'nearby'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $categories = [Business::CATEGORY_RESTAURANT, Business::CATEGORY_CAFE];

        $count = Business::query()
            ->active()
            ->whereIn('category', $categories)
            ->count();

        if ($count === 0) {
            return null;
        }

        $deals = Promotion::query()
            ->visible()
            ->whereHas('business', fn ($query) => $query
                ->active()
                ->whereIn('category', $categories))
            ->count();

        $label = $this->count($count, 'place');

        if ($deals > 0) {
            $label .= ' · '.$this->count($deals, 'deal');
        }

        return $this->entry($label, StatusTone::NEUTRAL);
    }
}
