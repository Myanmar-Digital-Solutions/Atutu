<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Payments\Models\Payment;
use App\Modules\Wallet\Models\LedgerReconciliation;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Support\Collection;

/**
 * Reconciles what each payment provider reports settled (succeeded wallet
 * top-ups) against the credits actually posted to user wallets. A callback that
 * succeeded a payment without crediting, or credited twice, shows up as a
 * non-zero variance. Read-only against the ledger: it records snapshots, never
 * moves money.
 */
class ReconciliationService
{
    public function __construct(private readonly WalletService $wallets) {}

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        return Payment::query()
            ->distinct()
            ->orderBy('gateway')
            ->pluck('gateway')
            ->map(fn ($gateway) => (string) $gateway)
            ->all();
    }

    /**
     * @return Collection<int, LedgerReconciliation>
     */
    public function reconcile(?string $provider = null): Collection
    {
        $providers = $provider !== null && $provider !== ''
            ? [strtolower(trim($provider))]
            : $this->providers();

        $currency = (string) config('atutu.payments.currency', 'ATT');
        $paymentClass = (new Payment)->getMorphClass();

        return collect($providers)->map(function (string $gateway) use ($currency, $paymentClass): LedgerReconciliation {
            $paymentIds = Payment::query()
                ->where('gateway', $gateway)
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->where('metadata->purpose', 'wallet_topup')
                ->pluck('id');

            $providerAmount = (int) Payment::query()->whereIn('id', $paymentIds)->sum('amount');

            $ledgerAmount = (int) WalletTransaction::query()
                ->where('type', WalletTransaction::TYPE_CREDIT)
                ->where('reason', WalletTransaction::REASON_TOPUP)
                ->where('reference_type', $paymentClass)
                ->whereIn('reference_id', $paymentIds)
                ->sum('amount');

            $variance = $providerAmount - $ledgerAmount;

            $contraCode = WalletService::ACCOUNT_GATEWAY.':'.$gateway;
            $contra = Wallet::query()->where('code', $contraCode)->first()
                ?? Wallet::query()->where('code', WalletService::ACCOUNT_GATEWAY)->first();

            return LedgerReconciliation::query()->create([
                'provider' => $gateway,
                'currency' => $currency,
                'provider_amount' => $providerAmount,
                'ledger_amount' => $ledgerAmount,
                'variance' => $variance,
                'status' => $variance === 0
                    ? LedgerReconciliation::STATUS_MATCHED
                    : LedgerReconciliation::STATUS_VARIANCE,
                'payment_count' => $paymentIds->count(),
                'details' => [
                    'contra_code' => $contra?->code,
                    'contra_balance' => (int) ($contra->balance ?? 0),
                ],
                'reconciled_at' => now(),
            ]);
        });
    }
}
