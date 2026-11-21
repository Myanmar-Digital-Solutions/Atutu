<?php

namespace App\Modules\Rewards\Platform;

use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Takes loyalty points out of a member's balance when another app redeems them.
 */
final class RedeemPoints implements CapabilityHandler
{
    public function __construct(private readonly LoyaltyService $loyalty) {}

    public function capability(): string
    {
        return 'rewards.redeem';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'points' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $member = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($member === null) {
            return CapabilityResult::denied('rewards.redeem needs a member.');
        }

        $transaction = $this->loyalty->debit(
            $member,
            (int) $request->required('points'),
            (string) ($request->string('reason') ?? $request->consumerSlug ?? 'platform'),
            note: $request->string('note'),
        );

        return CapabilityResult::ok([
            'loyalty_transaction_id' => $transaction->id,
            'points' => -(int) $transaction->points,
            'balance' => $this->loyalty->balance($member),
        ], 'Points redeemed.');
    }
}
