<?php

namespace App\Modules\Wallet\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\MiniApps\Platform\PlatformAudit;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;

/**
 * Puts money back into a member's wallet on behalf of the mini app that asked.
 */
final class RefundWallet implements CapabilityHandler
{
    public function __construct(private readonly WalletService $wallets) {}

    public function capability(): string
    {
        return 'wallet.refund';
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
        $payee = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($payee === null) {
            return CapabilityResult::denied('wallet.refund needs a member to pay.');
        }

        $transaction = $this->wallets->credit(
            $payee,
            (int) $request->required('amount'),
            WalletTransaction::REASON_REFUND,
            metadata: PlatformAudit::for($request, $request->array('metadata')),
            description: (string) ($request->string('description')
                ?? $request->string('reason')
                ?? 'Platform refund from '.($request->consumerSlug ?? 'another mini app')),
        );

        return CapabilityResult::ok([
            'wallet_transaction_id' => $transaction->id,
            'balance_after' => (int) $transaction->balance_after,
            'amount' => (int) $transaction->amount,
        ], 'Wallet refunded.');
    }
}
