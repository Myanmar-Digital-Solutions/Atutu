<?php

namespace App\Modules\Rewards\Support\Manifests;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Points earned on spend and spent on rewards.
 *
 * Awarding and redeeming go through the `rewards.*` capabilities so no mini app can
 * mint points for itself.
 */
final class RewardsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'rewards';

    protected string $name = 'Rewards';

    protected string $description = 'Earn points on every purchase and climb reward tiers.';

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
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'rewards', label: 'Rewards'),
            'reward' => MiniAppLink::make('reward', 'rewards', ['id', 'reward_id'], label: 'Reward'),
        ];
    }

    public function entities(): array
    {
        return ['rewards.account'];
    }

    public function relatedApps(): array
    {
        return ['membership', 'mingalarpar', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $points = (int) (LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance') ?? 0);

        return $this->entry($this->number($points).' pts', $points > 0 ? StatusTone::POSITIVE : StatusTone::NEUTRAL);
    }
}
