<?php

namespace App\Modules\Trade\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;

/**
 * Wholesale and retail listings with an inquiry step before any money moves.
 */
final class TradeManifest extends AbstractMiniAppModule
{
    protected string $slug = 'trade';

    protected string $name = 'Trade';

    protected string $description = 'Buy and sell wholesale, retail and marketplace offers.';

    protected string $icon = 'handshake';

    protected string $color = '#047857';

    protected int $position = 18;

    protected string $module = 'Trade';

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
            'home' => MiniAppLink::make('home', 'trade', label: 'Trade'),
            'listing' => MiniAppLink::make('listing', 'trade', [
                'trade_listing_id',
                'trade_inquiry_id',
                'status',
            ], label: 'Trade listing'),
            'inquiries' => MiniAppLink::make('inquiries', 'trade-inquiries', ['trade_listing_id', 'trade_inquiry_id'], label: 'Inquiries'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('trade.', 'trade.listing', ['trade_listing_id', 'trade_inquiry_id', 'status']),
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
                'Trade listings',
                TradeListing::class,
                ['title', 'description', 'category', 'location'],
                'listing',
                'title',
                ['trade_listing_id' => 'id'],
                'location',
                'visible',
            ),
        ];
    }

    public function entities(): array
    {
        return ['trade.listing', 'trade.inquiry'];
    }

    public function relatedApps(): array
    {
        return ['marketplace', 'businesses', 'delivery'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $listingIds = TradeListing::query()->where('user_id', $user->id)->pluck('id');

        $inquiries = $listingIds->isEmpty()
            ? 0
            : TradeInquiry::query()
                ->whereIn('trade_listing_id', $listingIds)
                ->where('status', TradeInquiry::STATUS_PENDING)
                ->count();

        if ($inquiries > 0) {
            return $this->entry($this->count($inquiries, 'inquiry', 'inquiries'), StatusTone::INFO, $inquiries);
        }

        $active = TradeListing::query()
            ->where('user_id', $user->id)
            ->where('status', TradeListing::STATUS_ACTIVE)
            ->count();

        return $active > 0
            ? $this->entry($this->count($active, 'listing').' live', StatusTone::NEUTRAL)
            : null;
    }
}
