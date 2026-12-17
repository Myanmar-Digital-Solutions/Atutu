<?php

namespace App\Modules\Delivery\Support\Manifests;

use App\Modules\Delivery\Models\Delivery;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Parcels, courier partners and tracking.
 */
final class DeliveryManifest extends AbstractMiniAppModule
{
    protected string $slug = 'delivery';

    protected string $name = 'Delivery & Logistics';

    protected string $description = 'Parcel Tracking၊ Delivery Booking၊ Courier Services နှင့် Order Tracking။';

    protected string $icon = 'local_shipping';

    protected string $color = '#EA580C';

    protected int $position = 33;

    protected string $module = 'Delivery';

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
            'home' => MiniAppLink::make('home', 'delivery', label: 'Delivery'),
            'parcel' => MiniAppLink::make('parcel', 'delivery-detail', [
                'delivery_id',
                'code',
                'status',
                'driver_user_id',
                'courier_partner_id',
            ], label: 'Parcel'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('delivery.', 'delivery.parcel', [
                'delivery_id',
                'code',
                'status',
                'driver_user_id',
                'courier_partner_id',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['delivery.parcel'];
    }

    public function relatedApps(): array
    {
        return ['shop', 'taxi', 'chat'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Delivery::query()->where('user_id', $user->id)->active()->count();

        return $count > 0 ? $this->entry($count.' on the way', StatusTone::ACTIVE, $count) : null;
    }
}
