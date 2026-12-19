<?php

namespace App\Modules\Savings\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Users\Models\User;

/**
 * Savings plans, interest-bearing accounts and withdrawals.
 *
 * Nested by design instead of a launcher tile: the mobile launcher carries it among
 * the client-side optional apps (`_clientApps`), which opens `SavingsPage`, and the
 * wallet and income hub link across to it. It funds the `investment` income stream,
 * so it is marked financial while staying out of the launcher grid.
 */
final class SavingsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'savings';

    protected string $name = 'Savings';

    protected string $description = 'Save with a plan, earn interest and withdraw when it suits.';

    protected string $icon = 'account_balance';

    protected string $color = '#047857';

    protected int $position = 69;

    protected string $module = 'Savings';

    protected bool $financial = true;

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'savings', label: 'Savings'),
            'plan' => MiniAppLink::make('plan', 'savings-plan', ['plan_id'], label: 'Savings plan'),
            'account' => MiniAppLink::make('account', 'savings-account', ['account_id'], label: 'Savings account'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['savings.account', 'savings.plan'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['wallet', 'income', 'go'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $active = SavingsAccount::query()
            ->where('user_id', $user->id)
            ->where('status', SavingsAccount::STATUS_ACTIVE)
            ->count();

        if ($active === 0) {
            return null;
        }

        return $this->entry($this->count($active, 'savings account'), StatusTone::POSITIVE, $active);
    }
}
