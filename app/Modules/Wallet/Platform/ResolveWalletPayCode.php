<?php

namespace App\Modules\Wallet\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Wallet\Services\WalletPayCodeService;

/**
 * Issues or reads the short code a member shows to be paid.
 *
 * One capability covers both halves because a mini app only ever needs one of them:
 * a tip screen asks for a fresh code, a payment screen presents a scanned code and
 * wants to know whose it is.
 */
final class ResolveWalletPayCode implements CapabilityHandler
{
    public function __construct(private readonly WalletPayCodeService $codes) {}

    public function capability(): string
    {
        return 'wallet.pay_code';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['nullable', 'string', 'max:64'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $token = $request->string('token');

        if ($token !== null) {
            $payee = $this->codes->resolve($token);

            return CapabilityResult::ok([
                'user_id' => $payee->id,
                'name' => $payee->name,
                'token' => $token,
            ], 'Pay code resolved.');
        }

        $owner = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($owner === null) {
            return CapabilityResult::denied('wallet.pay_code needs a member to issue for.');
        }

        return CapabilityResult::ok($this->codes->issue($owner), 'Pay code issued.');
    }
}
