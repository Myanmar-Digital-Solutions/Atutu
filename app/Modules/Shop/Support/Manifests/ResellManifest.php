<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\CurrencyService;

/**
 * Selling other people's goods for a cut.
 *
 * The door is the same one the income hub opens from its "ways to earn" list, so a
 * member who has never resold lands on the catalogue while one already sharing links
 * lands on their shelf. The badge is money waiting for a person to release it, since
 * a held commission is the only thing here that cannot resolve itself.
 */
final class ResellManifest extends AbstractMiniAppModule
{
    protected string $slug = 'resell';

    protected string $name = 'Resell';

    protected string $description = 'Share products you rate and keep a cut of every sale they bring.';

    protected string $icon = 'sell';

    protected string $color = '#4A044E';

    protected int $position = 46;

    protected string $module = 'Shop';

    protected bool $financial = true;

    public function __construct(
        private readonly ResellerService $resellers,
        private readonly CurrencyService $currency,
    ) {}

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
            'home' => MiniAppLink::make('home', 'resell', label: 'My shelf'),
            'catalogue' => MiniAppLink::make('catalogue', 'resell-catalogue', label: 'Find products'),
            'earnings' => MiniAppLink::make('earnings', 'resell-earnings', ['reseller_earning_id'], label: 'Commissions'),
            'programs' => MiniAppLink::make('programs', 'resell-programs', ['reseller_program_id'], label: 'Let others sell'),
            'cash_out' => MiniAppLink::make('cash_out', 'wallet-withdraw', label: 'Cash out'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('reseller.earning', 'resell.earnings', ['reseller_earning_id']),
            NotificationRoute::for('reseller.reversed', 'resell.earnings', ['reseller_earning_id']),
            NotificationRoute::for('reseller.program', 'resell.programs', ['reseller_program_id']),
            NotificationRoute::prefixed('reseller.', 'resell.home'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['reseller.program', 'reseller.earning'];
    }

    public function relatedApps(): array
    {
        return ['shop', 'marketplace', 'income', 'wallet', 'go'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        if (! $this->resellers->enabled()) {
            return null;
        }

        $held = ResellerEarning::query()
            ->where('user_id', $user->id)
            ->where('status', ResellerEarning::STATUS_PENDING)
            ->count();

        if ($held > 0) {
            return $this->entry($this->count($held, 'commission held'), StatusTone::WARNING, $held);
        }

        $links = ResellerLink::query()
            ->where('user_id', $user->id)
            ->where('status', ResellerLink::STATUS_ACTIVE)
            ->count();

        if ($links === 0) {
            return $this->entry('Find something to sell', StatusTone::NEUTRAL);
        }

        $earned = $this->resellers->paidThisMonth($user);

        if ($earned <= 0) {
            return $this->entry($this->count($links, 'product').' ready', StatusTone::INFO);
        }

        return $this->entry(
            $this->currency->format($earned, (string) config('atutu.wallet.currency', 'ATT')).' this month',
            StatusTone::POSITIVE,
        );
    }
}
