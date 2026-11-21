<?php

namespace App\Modules\Mingalarpar\Platform;

use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Redeems a member's Mingalarpar card against a merchant's bill.
 */
final class RedeemMingalarparCard implements CapabilityHandler
{
    public function __construct(private readonly MingalarparService $mingalarpar) {}

    public function capability(): string
    {
        return 'mingalarpar.redeem';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:120'],
            'bill_amount' => ['required', 'integer', 'min:1'],
            'business_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $merchant = $request->actor;

        if ($merchant === null) {
            return CapabilityResult::denied('mingalarpar.redeem is a merchant action.');
        }

        $redemption = $this->mingalarpar->redeem(
            $merchant,
            (string) $request->required('token'),
            (int) $request->required('bill_amount'),
            $request->string('note'),
            $request->int('business_id'),
        );

        return CapabilityResult::ok([
            'redemption_id' => $redemption->id,
            'discount' => (int) ($redemption->discount_amount ?? 0),
            'paid' => (int) ($redemption->final_amount ?? 0),
        ], 'Card redeemed.');
    }
}
