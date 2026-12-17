<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;

/**
 * Physical goods: basket, orders, returns and the vendor storefronts behind them.
 */
final class ShopManifest extends AbstractMiniAppModule
{
    protected string $slug = 'shop';

    protected string $name = 'Shop';

    protected string $description = 'Everyday products delivered to your door.';

    protected string $icon = 'storefront';

    protected string $color = '#F97316';

    protected int $position = 1;

    protected string $module = 'Shop';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'rewards.award', 'membership.check', 'chat.share'];
    }

    public function publishes(): array
    {
        return ['shop.order.paid'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'shop-home', label: 'Shop'),
            'storefront' => MiniAppLink::make('storefront', 'shop', ['vendor_id'], label: 'Storefront'),
            'order' => MiniAppLink::make('order', 'order', [
                'order_id',
                'status',
                'vendor_id',
                'carrier',
                'tracking_number',
                'return_id',
            ], label: 'Order'),
            'library' => MiniAppLink::make('library', 'library', ['order_id'], label: 'Library'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('order.digital_ready', 'shop.library', ['order_id']),
            NotificationRoute::prefixed('order.', 'shop.order', [
                'order_id',
                'status',
                'vendor_id',
                'carrier',
                'tracking_number',
            ]),
            NotificationRoute::prefixed('return.', 'shop.order', ['order_id', 'return_id']),
            NotificationRoute::prefixed('shop.return.', 'shop.order', ['order_id', 'return_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'products',
                'Products',
                Product::class,
                ['name', 'description', 'brand', 'tags'],
                'storefront',
                'name',
                ['vendor_id' => 'vendor_id'],
                'description',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['shop.order', 'shop.product'];
    }

    public function relatedApps(): array
    {
        return ['delivery', 'coupons', 'wallet', 'marketplace'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $cart = (int) CartItem::query()->where('user_id', $user->id)->sum('quantity');

        if ($cart > 0) {
            return $this->entry($this->number($cart).' in cart', StatusTone::INFO, $cart);
        }

        $orders = Order::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED])
            ->count();

        return $orders > 0
            ? $this->entry($this->count($orders, 'order').' active', StatusTone::ACTIVE)
            : null;
    }
}
