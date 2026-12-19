<?php

namespace App\Modules\Rewards\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Rewards\Models\RewardCityCashAccount;
use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Users\Models\User;

/**
 * City Rewards: points earned at the brand family, spent back as a cash equivalent
 * at the till, on dated one-time vouchers, on City Cash and on airtime.
 *
 * Awarding and redeeming go through the `rewards.*` capabilities so no mini app can
 * mint points for itself. City Cash is the programme's own held balance, not the ATT
 * wallet, so this manifest consumes no wallet edge.
 */
final class RewardsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'rewards';

    protected string $name = 'City Rewards';

    protected string $description = 'Earn points at City Mart, Ocean, City Care, Seasons and more, then spend them as cash equivalent, vouchers, City Cash or airtime.';

    protected string $icon = 'stars';

    protected string $color = '#CA8A04';

    protected int $position = 13;

    protected string $module = 'Rewards';

    protected bool $financial = true;

    public function provides(): array
    {
        return ['rewards.award', 'rewards.redeem'];
    }

    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * Every screen the tile can open. The keys are the contract the deep links and the
     * notification targets are written against, so a new section is a new key here
     * before it is a screen in a client.
     *
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'rewards', label: 'City Rewards'),
            'reward' => MiniAppLink::make('reward', 'rewards', ['id', 'reward_id'], label: 'Reward'),
            'merchants' => MiniAppLink::make('merchants', 'rewards-merchants', label: 'Merchants'),
            'merchant' => MiniAppLink::make('merchant', 'rewards-merchants', ['merchant'], label: 'Brand'),
            'outlets' => MiniAppLink::make('outlets', 'rewards-outlets', ['merchant', 'city', 'q'], label: 'Outlets'),
            'card' => MiniAppLink::make('card', 'rewards-card', label: 'My card'),
            'vouchers' => MiniAppLink::make('vouchers', 'rewards-vouchers', ['status'], label: 'Vouchers'),
            'voucher' => MiniAppLink::make('voucher', 'rewards-vouchers', ['code'], label: 'Voucher'),
            'city_gift' => MiniAppLink::make('city_gift', 'rewards-city-gift', ['gift'], label: 'City Gift'),
            'city_cash' => MiniAppLink::make('city_cash', 'rewards-city-gift', ['tab'], label: 'City Cash', defaults: ['tab' => 'cash']),
            'telco' => MiniAppLink::make('telco', 'rewards-telco', label: 'Telco top-up'),
            'expiry' => MiniAppLink::make('expiry', 'rewards-expiry', label: 'Point expiry'),
        ];
    }

    /**
     * The two catalogues a member searches for by name: the brands they earn at and
     * the City Gift shelf.
     *
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'merchants',
                'Brands',
                RewardMerchant::class,
                ['name', 'name_my', 'summary', 'summary_my'],
                'merchant',
                'name',
                ['merchant' => 'slug'],
                'summary',
                'active',
            ),
            MiniAppSearch::make(
                'gifts',
                'City Gifts',
                RewardGift::class,
                ['name', 'name_my', 'description', 'description_my'],
                'city_gift',
                'name',
                ['gift' => 'slug'],
                'description',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['rewards.account', 'rewards.merchant', 'rewards.voucher', 'rewards.city_cash'];
    }

    public function relatedApps(): array
    {
        return ['membership', 'mingalarpar', 'bills', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $points = (int) (LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance') ?? 0);
        $cityCash = (int) (RewardCityCashAccount::query()->where('user_id', $user->id)->value('balance') ?? 0);

        $label = $this->number($points).' pts';

        if ($cityCash > 0) {
            $label .= ' + '.number_format($cityCash).' MMK';
        }

        return $this->entry($label, $points > 0 ? StatusTone::POSITIVE : StatusTone::NEUTRAL);
    }
}