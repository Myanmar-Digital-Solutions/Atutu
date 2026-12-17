<?php

namespace App\Modules\Subscriptions\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Services\SuiteSubscriptionService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bill page of the Business Suite: what the workspace is on, what it may move to,
 * and the wallet that pays for it.
 *
 * Buying needs no app licence — the paywall is exactly what these calls lift — so they
 * sit on the workspace seat check alone, and only an admin or the owner may spend the
 * business's money. Whoever subscribes pays from their own wallet, the same way a
 * seller buys a business plan.
 */
class SuiteBillingController extends Controller
{
    public function __construct(
        private readonly SuiteSubscriptionService $billing,
        private readonly WorkspaceService $workspaces,
    ) {}

    public function plans(): JsonResponse
    {
        return response()->json([
            'data' => $this->billing->plans(),
            'currency' => (string) config('atutu.suite.currency', 'MMK'),
            'paywall' => SuiteAvailability::requiresPaidPlan(),
        ]);
    }

    public function show(SuiteContext $context): JsonResponse
    {
        return response()->json([
            'data' => $this->billing->status($context->workspace()),
        ]);
    }

    public function subscribe(
        Request $request,
        SuiteContext $context,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertCanBill($context);

        $validated = $request->validate([
            'suite_plan_id' => ['required', 'integer', 'exists:suite_plans,id'],
        ], [
            'suite_plan_id.required' => 'Choose the plan the workspace is paying for.',
        ]);

        $plan = SuitePlan::query()->findOrFail($validated['suite_plan_id']);

        $subscription = $this->billing->subscribe($request->user(), $context->workspace(), $plan);

        $audit->log('suite.plan_subscribed', $request->user(), $subscription, [
            'workspace_id' => $context->id(),
            'suite_plan_id' => $plan->id,
            'price_paid' => (int) $subscription->price_paid,
        ]);

        return response()->json($this->payload($context, $subscription));
    }

    public function renew(
        Request $request,
        SuiteContext $context,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertCanBill($context);

        $validated = $request->validate([
            'suite_plan_id' => ['nullable', 'integer', 'exists:suite_plans,id'],
        ]);

        $plan = isset($validated['suite_plan_id'])
            ? SuitePlan::query()->findOrFail($validated['suite_plan_id'])
            : null;

        $subscription = $this->billing->renew($request->user(), $context->workspace(), $plan);

        $audit->log('suite.plan_renewed', $request->user(), $subscription, [
            'workspace_id' => $context->id(),
            'suite_plan_id' => $subscription->suite_plan_id,
        ]);

        return response()->json($this->payload($context, $subscription));
    }

    public function cancel(
        Request $request,
        SuiteContext $context,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertCanBill($context);

        $subscription = $this->billing->cancel($request->user(), $context->workspace());

        $audit->log('suite.plan_cancelled', $request->user(), $subscription, [
            'workspace_id' => $context->id(),
        ]);

        return response()->json($this->payload($context, $subscription));
    }

    /**
     * A plan is a switch that moves every seat in the workspace, so the same floor
     * that invites a team is the one allowed to pay for one.
     */
    private function assertCanBill(SuiteContext $context): void
    {
        abort_unless(
            $context->member()->atLeast(SuiteMember::ROLE_ADMIN),
            403,
            'Only a workspace admin or the owner can subscribe the workspace to a plan.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(SuiteContext $context, SuiteSubscription $subscription): array
    {
        $payment = $subscription->payment;

        return [
            'subscription' => [
                'id' => (int) $subscription->id,
                'plan' => $subscription->plan?->name,
                'status' => $subscription->status,
                'price_paid' => (int) $subscription->price_paid,
                'currency' => $subscription->currency,
                'period_start' => $subscription->current_period_start?->toIso8601String(),
                'period_end' => $subscription->current_period_end?->toIso8601String(),
                'payment' => $payment === null ? null : [
                    'id' => (int) $payment->id,
                    'amount' => (int) $payment->amount,
                    'currency' => $payment->currency,
                    'paid_at' => $payment->paid_at?->toIso8601String(),
                ],
            ],
            'billing' => $this->billing->status($context->workspace()),
            'apps' => $this->workspaces->appPayload($context->workspace(), $context->member()),
        ];
    }
}
