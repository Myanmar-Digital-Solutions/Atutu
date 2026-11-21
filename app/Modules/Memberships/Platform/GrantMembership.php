<?php

namespace App\Modules\Memberships\Platform;

use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Services\MembershipService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use Illuminate\Validation\Rule;

/**
 * Opens a membership for a member at another mini app's request.
 *
 * Granting is the one platform call an administrator must be making, because the
 * broker cannot tell a campaign reward apart from a member promoting themselves.
 */
final class GrantMembership implements CapabilityHandler
{
    public function __construct(private readonly MembershipService $memberships) {}

    public function capability(): string
    {
        return 'membership.grant';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'min:1'],
            'plan' => ['required', 'string', 'max:80'],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if ($actor === null || ! $actor->isAdmin()) {
            return CapabilityResult::denied('membership.grant is an administrator action.');
        }

        $plan = MembershipPlan::query()->active()->where('slug', $request->required('plan'))->first();

        if ($plan === null) {
            return CapabilityResult::failed('The requested plan is not available.', 404);
        }

        $member = $request->user('user_id');

        $subscription = $this->memberships->grant(
            $member,
            $plan,
            (string) $request->required('billing_cycle'),
            $request->int('days'),
            $actor,
        );

        return CapabilityResult::ok([
            'membership_subscription_id' => $subscription->id,
            'plan' => $plan->slug,
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ], 'Membership granted.');
    }
}
