<?php

namespace App\Modules\Cloud\Http\Controllers;

use App\Modules\Cloud\Http\Resources\CloudSubscriptionResource;
use App\Modules\Cloud\Models\CloudPlan;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Services\CloudFileService;
use App\Modules\Cloud\Services\CloudMeterService;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Selling space, and telling a member what they hold.
 *
 * One endpoint answers the storage screen completely — allowance, used, per source,
 * which sources are counted at all, and what happens when it runs out — because a gauge
 * assembled from four calls is a gauge that disagrees with itself. Purchases are
 * audited the way every other wallet debit is, since disk is a subscription the
 * platform has to be able to explain on a bill.
 */
class CloudController extends Controller
{
    public function index(
        Request $request,
        CloudQuotaService $quota,
        CloudFileService $files,
    ): JsonResponse {
        $user = $this->user($request);

        return response()->json([
            'data' => $quota->overview($user, $request->boolean('refresh')) + ['locker' => $files->stats($user)],
        ]);
    }

    public function plans(Request $request, CloudQuotaService $quota): JsonResponse
    {
        return response()->json([
            'data' => [
                'currency' => $quota->currency(),
                'free_gb' => $quota->freeGb(),
                'rate_per_gb_monthly' => $quota->ratePerGb(),
                'min_gb' => max(1, (int) config('atutu.cloud.min_gb', 1)),
                'max_gb' => (int) config('atutu.cloud.max_gb', 100),
                'yearly_discount_pct' => (int) config('atutu.cloud.yearly_discount_pct', 0),
                'cycles' => CloudPlan::CYCLES,
                'packs' => $quota->plans(),
            ],
        ]);
    }

    public function quote(Request $request, CloudQuotaService $quota): JsonResponse
    {
        $validated = $request->validate([
            'gigabytes' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) config('atutu.cloud.max_gb', 100))],
            'billing_cycle' => ['nullable', Rule::in(CloudPlan::CYCLES)],
            'cloud_plan_id' => ['nullable', 'integer', 'exists:cloud_plans,id'],
        ]);

        $plan = isset($validated['cloud_plan_id'])
            ? CloudPlan::query()->onSale()->findOrFail($validated['cloud_plan_id'])
            : null;

        $quote = $quota->quote(
            (int) ($validated['gigabytes'] ?? 1),
            $validated['billing_cycle'] ?? CloudPlan::CYCLE_MONTHLY,
            $plan,
        );

        $quote['currency'] = $quota->currency();
        $quote['per_gb_monthly'] = $quota->ratePerGb();

        return response()->json(['data' => $quote]);
    }

    public function purchase(
        Request $request,
        CloudQuotaService $quota,
        CloudMeterService $meter,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $this->user($request);

        $validated = $request->validate([
            'gigabytes' => ['required_without:cloud_plan_id', 'nullable', 'integer', 'min:1',
                'max:'.max(1, (int) config('atutu.cloud.max_gb', 100))],
            'billing_cycle' => ['nullable', Rule::in(CloudPlan::CYCLES)],
            'cloud_plan_id' => ['nullable', 'integer', 'exists:cloud_plans,id'],
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        abort_unless($quota->enabled(), 423, 'Cloud storage is not available on this platform.');

        $plan = isset($validated['cloud_plan_id'])
            ? CloudPlan::query()->onSale()->findOrFail($validated['cloud_plan_id'])
            : null;

        if ($plan !== null && ! $plan->offersCycle($validated['billing_cycle'] ?? CloudPlan::CYCLE_MONTHLY)) {
            return response()->json([
                'message' => 'That storage pack is not sold for this billing period.',
            ], 422);
        }

        $subscription = $quota->buy(
            $user,
            (int) ($validated['gigabytes'] ?? 1),
            $validated['billing_cycle'] ?? CloudPlan::CYCLE_MONTHLY,
            $plan,
            array_key_exists('auto_renew', $validated) ? (bool) $validated['auto_renew'] : null,
        );

        $meter->refresh($user);

        $audit->log('cloud.purchased', $user, $subscription, [
            'gigabytes' => (int) $subscription->gigabytes,
            'billing_cycle' => $subscription->billing_cycle,
            'price_paid' => (int) $subscription->price_paid,
            'cloud_plan_id' => $subscription->cloud_plan_id,
        ]);

        return response()->json([
            'data' => (new CloudSubscriptionResource($subscription))->resolve($request)
                + ['allowance_bytes' => $quota->allowanceBytes($user)],
        ], 201);
    }

    public function renew(
        Request $request,
        CloudQuotaService $quota,
        CloudMeterService $meter,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $this->user($request);
        $subscription = $this->subscription($request, $user);

        abort_unless($quota->enabled(), 423, 'Cloud storage is not available on this platform.');

        $subscription = $quota->renew($user, $subscription);
        $meter->refresh($user);

        $audit->log('cloud.renewed', $user, $subscription, [
            'price_paid' => (int) $subscription->price_paid,
        ]);

        return response()->json([
            'data' => (new CloudSubscriptionResource($subscription))->resolve($request),
        ]);
    }

    public function cancel(
        Request $request,
        CloudQuotaService $quota,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $this->user($request);
        $subscription = $quota->cancel($user, $this->subscription($request, $user));

        $audit->log('cloud.cancelled', $user, $subscription);

        return response()->json([
            'data' => (new CloudSubscriptionResource($subscription->refresh()->load('plan')))->resolve($request),
        ]);
    }

    public function autoRenew(
        Request $request,
        CloudQuotaService $quota,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate(['auto_renew' => ['required', 'boolean']]);
        $user = $this->user($request);
        $subscription = $quota->setAutoRenew($user, $this->subscription($request, $user), (bool) $validated['auto_renew']);

        $audit->log('cloud.auto_renew_updated', $user, $subscription, [
            'auto_renew' => (bool) $validated['auto_renew'],
        ]);

        return response()->json([
            'data' => (new CloudSubscriptionResource($subscription))->resolve($request),
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in to use cloud storage.');

        return $user;
    }

    /**
     * A member may act on their own windows only, and a foreign id reads as missing.
     */
    private function subscription(Request $request, User $user): CloudSubscription
    {
        $validated = $request->validate([
            'cloud_subscription_id' => ['required', 'integer', 'exists:cloud_subscriptions,id'],
        ]);

        $subscription = CloudSubscription::query()->with('plan')->findOrFail($validated['cloud_subscription_id']);

        abort_if((int) $subscription->user_id !== (int) $user->id, 404, 'No such storage purchase.');

        return $subscription;
    }
}
