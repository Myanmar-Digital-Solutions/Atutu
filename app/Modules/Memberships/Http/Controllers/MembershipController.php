<?php

namespace App\Modules\Memberships\Http\Controllers;

use App\Modules\Memberships\Http\Resources\MembershipPlanResource;
use App\Modules\Memberships\Http\Resources\MembershipSubscriptionResource;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Memberships\Services\MembershipService;
use App\Modules\Rewards\Support\TierProgram;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class MembershipController extends Controller
{
    public const PLANS_CACHE_KEY = 'atutu.membership.plans.v1';

    public function plans(Request $request): JsonResponse
    {
        $plans = MembershipPlan::hydrate(Cache::remember(
            self::PLANS_CACHE_KEY,
            (int) config('atutu.cache.membership_plans_ttl', 300),
            fn () => MembershipPlan::query()->active()->ordered()->get()
                ->map(fn (MembershipPlan $plan) => $plan->getAttributes())
                ->values()
                ->all(),
        ));

        return response()->json([
            'data' => $plans
                ->map(fn (MembershipPlan $plan) => (new MembershipPlanResource($plan))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, MembershipService $memberships, LoyaltyService $loyalty): JsonResponse
    {
        $subscription = $memberships->current($request->user());
        $account = $loyalty->account($request->user());
        $tier = TierProgram::summary((int) $account->lifetime_spend);

        return response()->json([
            'data' => [
                'is_premium' => $subscription !== null,
                'subscription' => $subscription === null
                    ? null
                    : (new MembershipSubscriptionResource($subscription))->resolve($request),
                'loyalty' => [
                    'points_balance' => (int) $account->points_balance,
                    'lifetime_points' => (int) $account->lifetime_points,
                    'lifetime_spend' => (int) $account->lifetime_spend,
                    'point_value' => (int) config('atutu.loyalty.point_value', 1),
                    'max_redeem_percent' => (int) config('atutu.loyalty.max_redeem_percent', 50),
                    'tier' => $tier['tier'],
                    'next_tier' => $tier['next_tier'],
                    'tier_progress' => $tier['tier_progress'],
                    'spend_to_next' => $tier['spend_to_next'],
                ],
            ],
        ]);
    }

    public function subscribe(
        Request $request,
        MembershipService $memberships,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'billing_cycle' => ['nullable', Rule::in(MembershipPlan::billingCycles())],
            'use_wallet' => ['nullable', 'boolean'],
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        $plan = MembershipPlan::query()->findOrFail($validated['membership_plan_id']);

        $subscription = $memberships->subscribe(
            $request->user(),
            $plan,
            $validated['billing_cycle'] ?? MembershipPlan::CYCLE_MONTHLY,
            ($validated['use_wallet'] ?? true) === true,
            array_key_exists('auto_renew', $validated) ? (bool) $validated['auto_renew'] : null,
        );

        $audit->log('membership.subscribed', $request->user(), $subscription, [
            'plan_id' => $plan->id,
            'billing_cycle' => $subscription->billing_cycle,
            'price_paid' => $subscription->price_paid,
        ]);

        return response()->json(
            (new MembershipSubscriptionResource($subscription))->resolve($request),
            201,
        );
    }

    public function cancel(
        Request $request,
        MembershipService $memberships,
        AuditLogger $audit,
    ): JsonResponse {
        $subscription = $memberships->cancel($request->user());

        $audit->log('membership.cancelled', $request->user(), $subscription);

        return response()->json(
            (new MembershipSubscriptionResource($subscription))->resolve($request),
        );
    }

    public function autoRenew(
        Request $request,
        MembershipService $memberships,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'auto_renew' => ['required', 'boolean'],
        ]);

        $subscription = $memberships->updateAutoRenew(
            $request->user(),
            (bool) $validated['auto_renew'],
        );

        $audit->log('membership.auto_renew_updated', $request->user(), $subscription, [
            'auto_renew' => (bool) $validated['auto_renew'],
        ]);

        return response()->json(
            (new MembershipSubscriptionResource($subscription))->resolve($request),
        );
    }
}
