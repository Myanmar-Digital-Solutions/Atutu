<?php

namespace App\Modules\Marketplace\Support\Manifests;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Second-hand goods between members, with offers and PointBid auctions on top.
 */
final class MarketplaceManifest extends AbstractMiniAppModule
{
    protected string $slug = 'marketplace';

    protected string $name = 'Marketplace';

    protected string $description = 'Buy and sell new or used things near you.';

    protected string $icon = 'sell';

    protected string $color = '#EA580C';

    protected int $position = 19;

    protected string $module = 'Marketplace';

    public function consumes(): array
    {
        return ['wallet.refund', 'chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'marketplace', label: 'Marketplace'),
            'listing' => MiniAppLink::make('listing', 'marketplace', [
                'marketplace_listing_id',
                'marketplace_offer_id',
            ], label: 'Listing'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('marketplace.', 'marketplace.listing', [
                'marketplace_listing_id',
                'marketplace_offer_id',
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
                'listings',
                'Listings',
                MarketplaceListing::class,
                ['title', 'description', 'brand', 'location'],
                'listing',
                'title',
                ['marketplace_listing_id' => 'id'],
                'location',
                'visible',
            ),
        ];
    }

    public function entities(): array
    {
        return ['marketplace.listing', 'marketplace.offer'];
    }

    public function relatedApps(): array
    {
        return ['trade', 'delivery', 'chat'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $listingIds = MarketplaceListing::query()->where('user_id', $user->id)->pluck('id');

        $offers = $listingIds->isEmpty()
            ? 0
            : MarketplaceOffer::query()
                ->whereIn('marketplace_listing_id', $listingIds)
                ->where('status', MarketplaceOffer::STATUS_PENDING)
                ->count();

        if ($offers > 0) {
            return $this->entry($this->count($offers, 'offer'), StatusTone::INFO, $offers);
        }

        $active = MarketplaceListing::query()->where('user_id', $user->id)->visible()->count();

        return $active > 0
            ? $this->entry($this->count($active, 'listing').' live', StatusTone::NEUTRAL)
            : null;
    }
}
