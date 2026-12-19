<?php

namespace App\Modules\Bills\Support\Manifests;

use App\Modules\Bills\Models\BillAccount;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Airtime, data packages and utility bills.
 */
final class BillsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'bills';

    protected string $name = 'Mobile & Bills';

    protected string $description = 'Top up phones, buy data packages and pay electricity or water bills.';

    protected string $icon = 'receipt_long';

    protected string $color = '#2563EB';

    protected int $position = 31;

    protected string $module = 'Bills';

    protected bool $financial = true;

    /**
     * A bill is paper before it is a payment, so the member's own scans are the quickest way
     * to fill one in: find the meter card, read the number off it. Both edges are declared
     * rather than assumed, which is what lets an operator pause the scanner without a deploy.
     *
     * @return list<string>
     */
    public function consumes(): array
    {
        return ['wallet.charge', 'notifications.send', 'doc-scanner.find', 'doc-scanner.text'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'bills', label: 'Mobile & Bills'),
            'account' => MiniAppLink::make('account', 'bills', ['account_id', 'provider_slug', 'category'], label: 'Bill account'),
            'payment' => MiniAppLink::make('payment', 'bills', [
                'payment_id',
                'reference',
                'provider_slug',
                'category',
                'kind',
                'status',
            ], label: 'Payment'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('bill.', 'bills.payment', [
                'payment_id',
                'reference',
                'provider_slug',
                'category',
                'kind',
                'status',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['bill.account', 'bill.payment'];
    }

    public function relatedApps(): array
    {
        return ['wallet', 'rewards', 'public-services'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = BillAccount::query()->where('user_id', $user->id)->count();

        return $count > 0 ? $this->entry($this->count($count, 'account'), StatusTone::NEUTRAL) : null;
    }
}
