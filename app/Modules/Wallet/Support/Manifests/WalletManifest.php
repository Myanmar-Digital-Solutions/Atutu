<?php

namespace App\Modules\Wallet\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Services\CurrencyService;

/**
 * The purse every other mini app pays through.
 *
 * Wallet is the platform's only money mover: shops, rides, tables and courses all
 * ask `wallet.charge` instead of touching the balance column, which is what keeps
 * one ledger, one idempotency rule and one audit trail.
 */
final class WalletManifest extends AbstractMiniAppModule
{
    protected string $slug = 'wallet';

    protected string $name = 'Wallet';

    protected string $description = 'Balance, top-ups and transfers.';

    protected string $icon = 'wallet';

    protected string $color = '#16A34A';

    protected int $position = 0;

    protected string $module = 'Wallet';

    protected bool $financial = true;

    public function __construct(private readonly CurrencyService $currency) {}

    public function provides(): array
    {
        return ['wallet.charge', 'wallet.refund', 'wallet.balance', 'wallet.pay_code'];
    }

    public function consumes(): array
    {
        return ['chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'wallet', label: 'Wallet'),
            'transaction' => MiniAppLink::make('transaction', 'wallet', [
                'payment_id',
                'payment_method_id',
                'withdrawal_id',
                'wallet_transaction_id',
                'transfer_id',
            ], label: 'Wallet entry'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('payment.refunded', 'wallet.transaction', ['payment_id']),
            NotificationRoute::prefixed('wallet.', 'wallet.transaction', [
                'payment_id',
                'payment_method_id',
                'withdrawal_id',
                'wallet_transaction_id',
                'transfer_id',
            ]),
        ];
    }

    public function entities(): array
    {
        return ['wallet.payment', 'wallet.transfer'];
    }

    public function relatedApps(): array
    {
        return ['bills', 'red-packet', 'rewards', 'savings'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('type', Wallet::TYPE_USER)
            ->first();

        if ($wallet === null) {
            $currency = (string) config('atutu.wallet.currency', 'ATT');

            return $this->entry($this->currency->format(0, $currency), StatusTone::NEUTRAL);
        }

        if ((string) $wallet->status === Wallet::STATUS_FROZEN) {
            return $this->entry('Wallet frozen', StatusTone::WARNING);
        }

        return $this->entry(
            $this->currency->format((int) $wallet->balance, (string) $wallet->currency),
            StatusTone::POSITIVE,
        );
    }
}
