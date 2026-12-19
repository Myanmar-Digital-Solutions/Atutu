<?php

namespace App\Modules\PointBid\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\Users\Models\User;

/**
 * Point-funded auctions and private deals riding on marketplace listings.
 */
final class PointBidManifest extends AbstractMiniAppModule
{
    protected string $slug = 'pointbid';

    protected string $name = 'PointBid';

    protected string $description = 'Bid with points on marketplace listings.';

    protected string $icon = 'trophy';

    protected string $color = '#1E293B';

    protected int $position = 61;

    protected string $module = 'PointBid';

    protected bool $financial = true;

    protected bool $tile = false;

    public function consumes(): array
    {
        return ['wallet.charge', 'rewards.redeem', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'pointbid', label: 'PointBid'),
            'auction' => MiniAppLink::make('auction', 'pointbid', [
                'marketplace_listing_id',
                'pointbid_auction_id',
                'pointbid_transaction_id',
                'pointbid_private_transaction_id',
                'pointbid_offer_id',
                'pointbid_private_offer_id',
                'pointbid_prediction_id',
                'pointbid_review_id',
                'pointbid_dispute_id',
            ], label: 'Auction'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('pointbid.', 'pointbid.auction', [
                'marketplace_listing_id',
                'pointbid_auction_id',
                'pointbid_transaction_id',
                'pointbid_private_transaction_id',
                'pointbid_offer_id',
                'pointbid_private_offer_id',
                'pointbid_prediction_id',
                'pointbid_review_id',
                'pointbid_dispute_id',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['pointbid.auction', 'pointbid.review', 'pointbid.dispute'];
    }

    public function relatedApps(): array
    {
        return ['marketplace', 'rewards', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $active = PointBidAuctionBid::query()
            ->where('user_id', $user->id)
            ->where('status', PointBidAuctionBid::STATUS_ACTIVE)
            ->count();

        if ($active === 0) {
            return null;
        }

        return $this->entry($this->count($active, 'active bid'), StatusTone::ACTIVE, $active);
    }
}
