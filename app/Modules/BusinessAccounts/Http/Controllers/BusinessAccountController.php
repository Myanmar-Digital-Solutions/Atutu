<?php

namespace App\Modules\BusinessAccounts\Http\Controllers;

use App\Modules\BusinessAccounts\Http\Resources\BusinessAddonPurchaseResource;
use App\Modules\BusinessAccounts\Http\Resources\BusinessAddonResource;
use App\Modules\BusinessAccounts\Http\Resources\BusinessPlanResource;
use App\Modules\BusinessAccounts\Http\Resources\BusinessSubscriptionResource;
use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusinessAccountController extends Controller
{
    public function plans(Request $request): JsonResponse
    {
        $plans = BusinessPlan::query()->active()->ordered()->get();

        return response()->json([
            'data' => $plans
                ->map(fn (BusinessPlan $plan) => (new BusinessPlanResource($plan))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function addons(Request $request): JsonResponse
    {
        $addons = BusinessAddon::query()->active()->ordered()->get();

        return response()->json([
            'data' => $addons
                ->map(fn (BusinessAddon $addon) => (new BusinessAddonResource($addon))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, BusinessAccountService $accounts): JsonResponse
    {
        $vendor = $this->vendor($request);
        $subscription = $accounts->currentSubscription($vendor);
        $purchases = $accounts->currentAddonPurchases($vendor);
        $entitlements = $accounts->entitlements($vendor, $subscription, $purchases);

        return response()->json([
            'data' => [
                'vendor' => [
                    'id' => $vendor->id,
                    'name' => $vendor->name,
                    'slug' => $vendor->slug,
                    'status' => $vendor->status,
                    'is_verified' => (bool) $vendor->is_verified,
                ],
                'subscription' => $subscription === null
                    ? null
                    : (new BusinessSubscriptionResource($subscription))->resolve($request),
                'history' => $accounts
                    ->subscriptionHistory($vendor, 10)
                    ->map(fn ($item) => (new BusinessSubscriptionResource($item))->resolve($request))
                    ->values()
                    ->all(),
                'addons' => $purchases
                    ->map(fn ($purchase) => (new BusinessAddonPurchaseResource($purchase))->resolve($request))
                    ->values()
                    ->all(),
                'entitlements' => $entitlements,
                'usage' => $accounts->usage($vendor, $entitlements),
                'currency' => (string) config('atutu.business_accounts.currency', 'MMK'),
            ],
        ]);
    }

    public function subscribe(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'business_plan_id' => ['required', 'integer', 'exists:business_plans,id'],
            'use_wallet' => ['nullable', 'boolean'],
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        $vendor = $this->vendor($request);
        $plan = BusinessPlan::query()->findOrFail($validated['business_plan_id']);

        $subscription = $accounts->subscribe(
            $request->user(),
            $vendor,
            $plan,
            ($validated['use_wallet'] ?? true) === true,
            isset($validated['auto_renew']) ? (bool) $validated['auto_renew'] : null,
        );

        $audit->log('business.plan_subscribed', $request->user(), $subscription, [
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'price_paid' => $subscription->price_paid,
        ]);

        return response()->json(
            (new BusinessSubscriptionResource($subscription))->resolve($request),
            201,
        );
    }

    public function cancel(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $subscription = $accounts->cancel($request->user(), $vendor);

        $audit->log('business.plan_cancelled', $request->user(), $subscription, [
            'vendor_id' => $vendor->id,
        ]);

        return response()->json(
            (new BusinessSubscriptionResource($subscription))->resolve($request),
        );
    }

    public function updateAutoRenew(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'auto_renew' => ['required', 'boolean'],
        ]);

        $vendor = $this->vendor($request);
        $subscription = $accounts->updateAutoRenew(
            $request->user(),
            $vendor,
            (bool) $validated['auto_renew'],
        );

        $audit->log('business.auto_renew_updated', $request->user(), $subscription, [
            'vendor_id' => $vendor->id,
            'auto_renew' => (bool) $validated['auto_renew'],
        ]);

        return response()->json(
            (new BusinessSubscriptionResource($subscription))->resolve($request),
        );
    }

    public function renew(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'business_plan_id' => ['nullable', 'integer', 'exists:business_plans,id'],
        ]);

        $vendor = $this->vendor($request);
        $plan = isset($validated['business_plan_id'])
            ? BusinessPlan::query()->findOrFail($validated['business_plan_id'])
            : null;

        $subscription = $accounts->renew($request->user(), $vendor, $plan);

        $audit->log('business.plan_renewed', $request->user(), $subscription, [
            'vendor_id' => $vendor->id,
            'plan_id' => $subscription->business_plan_id,
            'price_paid' => $subscription->price_paid,
        ]);

        return response()->json(
            (new BusinessSubscriptionResource($subscription))->resolve($request),
        );
    }

    public function payments(Request $request, BusinessAccountService $accounts): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $history = $accounts->paymentHistory(
            $request->user(),
            (int) ($validated['limit'] ?? 20),
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
        );

        return response()->json([
            'data' => $history['data'],
            'meta' => ['next_before_id' => $history['next_before_id']],
        ]);
    }

    public function purchaseAddon(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'business_addon_id' => ['required', 'integer', 'exists:business_addons,id'],
        ]);

        $vendor = $this->vendor($request);
        $addon = BusinessAddon::query()->findOrFail($validated['business_addon_id']);
        $purchase = $accounts->purchaseAddon($request->user(), $vendor, $addon);

        $audit->log('business.addon_purchased', $request->user(), $purchase, [
            'vendor_id' => $vendor->id,
            'addon_id' => $addon->id,
            'price_paid' => $purchase->price_paid,
        ]);

        return response()->json(
            (new BusinessAddonPurchaseResource($purchase))->resolve($request),
            201,
        );
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        return $vendor;
    }
}
