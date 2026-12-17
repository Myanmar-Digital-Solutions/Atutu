<?php

namespace App\Modules\Memberships\Support\Manifests;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Paid membership: the plan a member buys once and spends against everywhere.
 *
 * Other mini apps ask `membership.check` instead of reading the subscription table,
 * which is what keeps one renewal rule across shop, learning and travel.
 */
final class MembershipManifest extends AbstractMiniAppModule
{
    protected string $slug = 'membership';

    protected string $name = 'Membership';

    protected string $description = 'Save more with a paid membership.';

    protected string $icon = 'workspace_premium';

    protected string $color = '#A16207';

    protected int $position = 11;

    protected string $module = 'Memberships';

    public function provides(): array
    {
        return ['membership.check', 'membership.grant'];
    }

    public function consumes(): array
    {
        return ['wallet.charge', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'membership', label: 'Membership'),
            'plan' => MiniAppLink::make('plan', 'membership', ['id', 'membership_plan_id'], label: 'Membership plan'),
            'subscription' => MiniAppLink::make('subscription', 'membership', ['membership_subscription_id'], label: 'My membership'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('membership.', 'membership.subscription', ['membership_subscription_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'plans',
                'Membership plans',
                MembershipPlan::class,
                ['name', 'description'],
                'plan',
                'name',
                ['membership_plan_id' => 'id'],
                'description',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['membership.subscription'];
    }

    public function relatedApps(): array
    {
        return ['rewards', 'mingalarpar', 'shop'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $subscription = MembershipSubscription::query()
            ->where('user_id', $user->id)
            ->current()
            ->latest('id')
            ->first();

        if ($subscription === null) {
            return $this->entry('Not a member', StatusTone::NEUTRAL);
        }

        return $subscription->ends_at !== null
            ? $this->entry('Until '.$this->dayLabel($subscription->ends_at), StatusTone::POSITIVE)
            : $this->entry('Active member', StatusTone::POSITIVE);
    }
}
