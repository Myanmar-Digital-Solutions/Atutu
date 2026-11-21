<?php

namespace App\Modules\BusinessAccounts\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;

/**
 * The seller side of a business account.
 *
 * Sales, payouts and applications all arrive here, and the shop mini app emits them
 * against these links so a vendor notification never needs a screen table of its own.
 */
final class VendorManifest extends AbstractMiniAppModule
{
    protected string $slug = 'vendor';

    protected string $name = 'Vendor';

    protected string $description = 'Sales, payouts and applications for your business.';

    protected string $icon = 'storefront';

    protected string $color = '#4A69BD';

    protected string $module = 'BusinessAccounts';

    protected bool $financial = true;

    protected bool $tile = false;

    public function provides(): array
    {
        return ['vendor.account'];
    }

    public function consumes(): array
    {
        return ['notifications.send', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'vendor', ['vendor_id'], label: 'Vendor'),
            'sale' => MiniAppLink::make('sale', 'vendor', ['vendor_id', 'order_id', 'amount'], label: 'Sale'),
            'detail' => MiniAppLink::make('detail', 'vendor', [
                'vendor_id',
                'status',
                'order_id',
                'amount',
            ], label: 'Vendor update'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('vendor.sale', 'vendor.sale', ['vendor_id', 'order_id', 'amount']),
            NotificationRoute::prefixed('vendor.', 'vendor.detail', ['vendor_id', 'status', 'order_id', 'amount']),
            NotificationRoute::prefixed('seller.', 'vendor.detail', ['vendor_id']),
        ];
    }

    public function entities(): array
    {
        return ['business.vendor'];
    }

    public function relatedApps(): array
    {
        return ['shop', 'businesses', 'income'];
    }
}
