<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Users\Models\User;

/**
 * Promo codes that shop checkout redeems.
 */
final class CouponManifest extends AbstractMiniAppModule
{
    protected string $slug = 'coupons';

    protected string $name = 'Coupons';

    protected string $description = 'Redeem promo codes at checkout.';

    protected string $icon = 'local_offer';

    protected string $color = '#0EA5E9';

    protected int $position = 10;

    protected string $module = 'Shop';

    public function consumes(): array
    {
        return ['membership.check'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'coupons', label: 'Coupons'),
            'redeem' => MiniAppLink::make('redeem', 'coupons', ['coupon_id', 'code'], label: 'Coupon'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'coupons',
                'Coupons',
                Coupon::class,
                ['name', 'description', 'issuer'],
                'redeem',
                'name',
                ['coupon_id' => 'id', 'code' => 'code'],
                'issuer',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['shop.coupon'];
    }

    public function relatedApps(): array
    {
        return ['shop', 'promotions', 'membership'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Coupon::query()->active()->count();

        return $count > 0 ? $this->entry($this->count($count, 'coupon'), StatusTone::NEUTRAL) : null;
    }
}
