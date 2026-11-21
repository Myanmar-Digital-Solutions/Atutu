<?php

namespace App\Modules\Rewards\Platform;

use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Rewards\Support\EarnProgram;
use Illuminate\Validation\Rule;

/**
 * Credits loyalty points on behalf of the mini app that earned them.
 *
 * The Rewards manifest owns the capability while the ledger lives with the loyalty
 * service, so this class is the one deliberate bridge between the two; every other
 * mini app reaches points through the broker instead of importing either.
 */
final class AwardPoints implements CapabilityHandler
{
    public function __construct(private readonly LoyaltyService $loyalty) {}

    public function capability(): string
    {
        return 'rewards.award';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'points' => ['required', 'integer', 'min:1'],
            'source' => ['nullable', Rule::in(array_keys(EarnProgram::sources()))],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $member = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($member === null) {
            return CapabilityResult::denied('rewards.award needs a member.');
        }

        $transaction = $this->loyalty->credit(
            $member,
            (int) $request->required('points'),
            (string) ($request->string('source') ?? $request->consumerSlug ?? 'platform'),
            note: $request->string('note'),
        );

        return CapabilityResult::ok([
            'loyalty_transaction_id' => $transaction->id,
            'points' => (int) $transaction->points,
            'balance' => $this->loyalty->balance($member),
        ], 'Points awarded.');
    }
}
