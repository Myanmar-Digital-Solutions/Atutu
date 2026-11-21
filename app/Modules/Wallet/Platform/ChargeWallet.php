<?php

namespace App\Modules\Wallet\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\MiniApps\Platform\PlatformAudit;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;

/**
 * Takes money out of a member's wallet on behalf of the mini app that asked.
 */
final class ChargeWallet implements CapabilityHandler
{
    public function __construct(private readonly WalletService $wallets) {}

    public function capability(): string
    {
        return 'wallet.charge';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'metadata' => ['nullable', 'array'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $payer = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($payer === null) {
            return CapabilityResult::denied('wallet.charge needs a member to charge.');
        }

        $transaction = $this->wallets->debit(
            $payer,
            (int) $request->required('amount'),
            WalletTransaction::REASON_PURCHASE,
            metadata: PlatformAudit::for($request, $request->array('metadata')),
            description: $this->description($request),
        );

        return CapabilityResult::ok([
            'wallet_transaction_id' => $transaction->id,
            'balance_after' => (int) $transaction->balance_after,
            'amount' => (int) $transaction->amount,
        ], 'Wallet charged.');
    }

    private function description(CapabilityRequest $request): string
    {
        return (string) ($request->string('description')
            ?? $request->string('reason')
            ?? 'Platform purchase from '.($request->consumerSlug ?? 'another mini app'));
    }
}
