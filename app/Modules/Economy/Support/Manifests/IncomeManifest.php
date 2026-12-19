<?php

namespace App\Modules\Economy\Support\Manifests;

use App\Modules\Economy\Services\IncomeService;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\CurrencyService;

/**
 * What a member earns, gathered from shop sales, jobs, HireMe and marketplace.
 *
 * Income never recomputes earnings; it reads the ledger the earning apps publish, so
 * one sale is counted once no matter which tile it came from.
 */
final class IncomeManifest extends AbstractMiniAppModule
{
    protected string $slug = 'income';

    protected string $name = 'Income';

    protected string $description = 'See everything you earn and grow every income stream.';

    protected string $icon = 'trending_up';

    protected string $color = '#059669';

    protected int $position = 17;

    protected string $module = 'Economy';

    public function __construct(
        private readonly IncomeService $income,
        private readonly CurrencyService $currency,
    ) {}

    public function consumes(): array
    {
        return ['wallet.balance', 'wallet.pay_code'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'income', label: 'Income'),
            'leaderboard' => MiniAppLink::make('leaderboard', 'income-leaderboard', label: 'Leaderboard'),
            'profile' => MiniAppLink::make('profile', 'income-profile', label: 'Income profile'),
        ];
    }

    public function relatedApps(): array
    {
        return ['wallet', 'shop', 'hireme', 'savings'];
    }

    /**
     * This month's net earnings, read from the same ledger the hub totals, so the
     * tile and the Income screen can never disagree.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $totals = $this->income->categoryTotals($user, now()->startOfMonth());
        $earned = max(0, (int) array_sum(array_column($totals, 'amount')));

        if ($earned === 0) {
            return $this->entry('No income this month', StatusTone::NEUTRAL);
        }

        return $this->entry(
            $this->currency->format($earned, (string) config('atutu.wallet.currency', 'ATT')).' this month',
            StatusTone::POSITIVE,
        );
    }
}
