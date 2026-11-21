<?php

namespace App\Modules\Economy\Support\Manifests;

use App\Modules\Economy\Services\GoService;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\CurrencyService;

/**
 * The member's working day, gathered from every money app at once.
 *
 * The tile counts what is waiting on the member — orders to pack, jobs to run, offers to
 * answer — and the hub hands each one to the app that owns it. Nothing is settled here;
 * the cockpit only decides what deserves attention next.
 */
final class GoManifest extends AbstractMiniAppModule
{
    protected string $slug = 'go';

    protected string $name = 'On the Go';

    protected string $description = 'Run your day of work and sales from anywhere, with every earning app in reach.';

    protected string $icon = 'bolt';

    protected string $color = '#9D174D';

    protected int $position = 45;

    protected string $module = 'Economy';

    public function __construct(
        private readonly GoService $go,
        private readonly CurrencyService $currency,
    ) {}

    public function consumes(): array
    {
        return ['wallet.balance'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'go', label: 'Today'),
            'queue' => MiniAppLink::make('queue', 'go', label: 'What needs me'),
            'earn' => MiniAppLink::make('earn', 'income', label: 'Ways to earn'),
            'cash_out' => MiniAppLink::make('cash_out', 'wallet-withdraw', label: 'Cash out'),
        ];
    }

    public function relatedApps(): array
    {
        return ['income', 'jobs', 'hireme', 'shop', 'marketplace', 'delivery', 'wallet'];
    }

    /**
     * The launcher line the member acts on: money earned this month, and the count of
     * things still waiting on them.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $waiting = $this->go->queue($user);

        if ($waiting > 0) {
            return $this->entry($this->number($waiting).' waiting', StatusTone::WARNING, $waiting);
        }

        $earned = $this->go->monthEarned($user);

        if ($earned <= 0) {
            return $this->entry('Open for business', StatusTone::NEUTRAL);
        }

        return $this->entry(
            $this->currency->format($earned, (string) config('atutu.wallet.currency', 'ATT')).' this month',
            StatusTone::POSITIVE,
        );
    }
}
