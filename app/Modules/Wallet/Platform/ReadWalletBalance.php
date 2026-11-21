<?php

namespace App\Modules\Wallet\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Services\CurrencyService;
use App\Modules\Wallet\Services\WalletService;

/**
 * Reports what a member holds, so another mini app can gate a purchase on it.
 */
final class ReadWalletBalance implements CapabilityHandler
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly CurrencyService $currency,
    ) {}

    public function capability(): string
    {
        return 'wallet.balance';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['user_id' => ['sometimes', 'integer', 'min:1']];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $owner = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($owner === null) {
            return CapabilityResult::denied('wallet.balance needs a member.');
        }

        $wallet = Wallet::query()
            ->where('user_id', $owner->id)
            ->where('type', Wallet::TYPE_USER)
            ->first();

        if ($wallet === null) {
            $currency = (string) config('atutu.wallet.currency', 'ATT');

            return CapabilityResult::ok([
                'balance' => 0,
                'formatted' => $this->currency->format(0, $currency),
                'currency' => $currency,
                'sufficient' => false,
            ], 'Member has no wallet yet.');
        }

        $balance = (int) $wallet->balance;
        $minimum = $this->wallets->minimumBalance();

        return CapabilityResult::ok([
            'balance' => $balance,
            'formatted' => $this->currency->format($balance, (string) $wallet->currency),
            'currency' => (string) $wallet->currency,
            'status' => (string) $wallet->status,
            'frozen' => (string) $wallet->status === Wallet::STATUS_FROZEN,
            'sufficient' => $balance > $minimum,
        ], 'Balance read.');
    }
}
