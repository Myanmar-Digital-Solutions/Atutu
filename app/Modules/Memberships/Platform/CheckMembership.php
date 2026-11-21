<?php

namespace App\Modules\Memberships\Platform;

use App\Modules\Memberships\Services\MembershipService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Answers "what is this member?" for a mini app that prices by standing.
 */
final class CheckMembership implements CapabilityHandler
{
    public function __construct(private readonly MembershipService $memberships) {}

    public function capability(): string
    {
        return 'membership.check';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'plan' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $member = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($member === null) {
            return CapabilityResult::denied('membership.check needs a member.');
        }

        $subscription = $this->memberships->current($member);
        $plan = $subscription?->plan;
        $wanted = $request->string('plan');

        $holds = $subscription !== null
            && ($wanted === null || $plan?->slug === $wanted);

        return CapabilityResult::ok([
            'active' => $subscription !== null,
            'holds' => $holds,
            'plan' => $plan === null ? null : array_filter([
                'id' => $plan->id,
                'slug' => $plan->slug,
                'name' => $plan->name,
                'tier_level' => (int) ($plan->tier_level ?? 0),
            ]),
            'ends_at' => $subscription?->ends_at?->toIso8601String(),
        ], $holds ? 'Membership is active.' : 'No matching membership.');
    }
}
