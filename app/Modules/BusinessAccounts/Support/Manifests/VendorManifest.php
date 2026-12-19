<?php

namespace App\Modules\BusinessAccounts\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;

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

    protected string $color = '#0284C7';

    protected int $position = 63;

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

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $vendor = Vendor::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        if ($vendor === null) {
            return null;
        }

        return match ($vendor->status) {
            Vendor::STATUS_ACTIVE => $this->entry('Shop active', StatusTone::POSITIVE),
            Vendor::STATUS_PENDING => $this->entry('Application under review', StatusTone::INFO),
            Vendor::STATUS_SUSPENDED => $this->entry('Shop suspended', StatusTone::WARNING),
            Vendor::STATUS_REJECTED => $this->entry('Application declined', StatusTone::WARNING),
            default => null,
        };
    }
}
