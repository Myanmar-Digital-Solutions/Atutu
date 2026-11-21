<?php

namespace App\Modules\BusinessAccounts\Http\Controllers;

use App\Modules\BusinessAccounts\Http\Resources\BusinessAddonResource;
use App\Modules\BusinessAccounts\Http\Resources\BusinessPlanResource;
use App\Modules\BusinessAccounts\Http\Resources\BusinessSubscriptionResource;
use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessAccountAdminController extends Controller
{
    private const PLAN_SORTS = ['newest', 'price', 'name', 'position'];

    public function metrics(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $now = now();
        $completed = Payment::query()
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->whereIn('subject_type', [BusinessSubscription::class, BusinessAddonPurchase::class]);

        $series = [];

        for ($day = Carbon::today()->subDays(13); $day->lte(Carbon::today()); $day->addDay()) {
            $series[$day->toDateString()] = [
                'label' => $day->format('M j'),
                'amount' => 0,
            ];
        }

        $daily = (clone $completed)
            ->where('created_at', '>=', Carbon::today()->subDays(13))
            ->selectRaw('DATE(created_at) as day, SUM(amount) as amount')
            ->groupBy('day')
            ->get();

        foreach ($daily as $row) {
            $day = (string) $row->day;

            if (isset($series[$day])) {
                $series[$day]['amount'] = (int) $row->amount;
            }
        }

        $planMix = BusinessSubscription::query()
            ->join('business_plans', 'business_plans.id', '=', 'business_subscriptions.business_plan_id')
            ->where('business_subscriptions.status', BusinessSubscription::STATUS_ACTIVE)
            ->where('business_subscriptions.ends_at', '>', $now)
            ->selectRaw('business_plans.name, COUNT(*) as subscribers')
            ->groupBy('business_plans.name')
            ->orderByDesc('subscribers')
            ->get()
            ->map(fn ($row) => [
                'plan' => (string) $row->name,
                'subscribers' => (int) $row->subscribers,
            ])
            ->all();

        return response()->json([
            'data' => [
                'subscriptions' => [
                    'active' => BusinessSubscription::query()
                        ->where('status', BusinessSubscription::STATUS_ACTIVE)
                        ->where('ends_at', '>', $now)
                        ->count(),
                    'expiring' => BusinessSubscription::query()
                        ->where('status', BusinessSubscription::STATUS_ACTIVE)
                        ->whereBetween('ends_at', [$now, $now->copy()->addDays(7)])
                        ->count(),
                    'cancelled' => BusinessSubscription::query()
                        ->whereNotNull('cancelled_at')
                        ->where('status', BusinessSubscription::STATUS_ACTIVE)
                        ->count(),
                    'expired' => BusinessSubscription::query()
                        ->where('status', BusinessSubscription::STATUS_EXPIRED)
                        ->count(),
                    'auto_renew' => BusinessSubscription::query()
                        ->where('status', BusinessSubscription::STATUS_ACTIVE)
                        ->where('auto_renew', true)
                        ->count(),
                ],
                'plans' => [
                    'total' => BusinessPlan::query()->count(),
                    'active' => BusinessPlan::query()->where('is_active', true)->count(),
                ],
                'addons' => [
                    'total' => BusinessAddon::query()->count(),
                    'active' => BusinessAddon::query()->where('is_active', true)->count(),
                    'purchases' => BusinessAddonPurchase::query()
                        ->where('status', BusinessAddonPurchase::STATUS_ACTIVE)
                        ->where('ends_at', '>', $now)
                        ->count(),
                ],
                'broadcasts' => [
                    'sent_this_month' => BusinessBroadcast::query()
                        ->where('status', BusinessBroadcast::STATUS_SENT)
                        ->where('sent_at', '>=', $now->copy()->startOfMonth())
                        ->count(),
                    'scheduled' => BusinessBroadcast::query()
                        ->where('status', BusinessBroadcast::STATUS_SCHEDULED)
                        ->count(),
                    'failed' => BusinessBroadcast::query()
                        ->where('status', BusinessBroadcast::STATUS_FAILED)
                        ->count(),
                ],
                'revenue' => [
                    'total' => (int) (clone $completed)->sum('amount'),
                    'last_30_days' => (int) (clone $completed)
                        ->where('created_at', '>=', $now->copy()->subDays(30))
                        ->sum('amount'),
                ],
                'plan_mix' => $planMix,
                'currency' => (string) config('atutu.business_accounts.currency', 'MMK'),
                'series' => array_values($series),
            ],
        ]);
    }

    public function plans(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'sort' => ['nullable', Rule::in(self::PLAN_SORTS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $sort = $validated['sort'] ?? 'position';
        $dir = strtolower($validated['dir'] ?? ($sort === 'position' ? 'asc' : 'desc'));

        $plans = BusinessPlan::query()
            ->orderBy($sort === 'newest' ? 'id' : $sort, $dir)
            ->get();

        return response()->json([
            'data' => $plans
                ->map(fn (BusinessPlan $plan) => (new BusinessPlanResource($plan))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function storePlan(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePlan($request, true);

        $plan = BusinessPlan::query()->create([
            ...$this->planAttributes($validated),
            'slug' => $this->uniqueSlug(BusinessPlan::class, 'business-plan', $validated['slug'] ?? null, (string) $validated['name']),
        ]);

        $audit->log('admin.business_plan_created', $request->user(), $plan, [
            'name' => $plan->name,
            'price' => $plan->price,
        ]);

        return response()->json([
            'data' => (new BusinessPlanResource($plan->refresh()))->resolve($request),
        ], 201);
    }

    public function updatePlan(Request $request, BusinessPlan $plan, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePlan($request, false, $plan);
        $attributes = $this->planAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniqueSlug(BusinessPlan::class, 'business-plan', $validated['slug'], $plan->name, $plan->id);
        }

        $plan->fill($attributes)->save();

        $audit->log('admin.business_plan_updated', $request->user(), $plan, [
            'fields' => array_keys($attributes),
        ]);

        return response()->json([
            'data' => (new BusinessPlanResource($plan->refresh()))->resolve($request),
        ]);
    }

    public function planStatus(Request $request, BusinessPlan $plan, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'pause'])],
        ]);

        $plan->forceFill(['is_active' => $validated['action'] === 'activate'])->save();

        $audit->log('admin.business_plan_'.$validated['action'], $request->user(), $plan);

        return response()->json([
            'data' => (new BusinessPlanResource($plan))->resolve($request),
        ]);
    }

    public function addons(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $addons = BusinessAddon::query()->ordered()->get();

        return response()->json([
            'data' => $addons
                ->map(fn (BusinessAddon $addon) => (new BusinessAddonResource($addon))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function storeAddon(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateAddon($request, true);

        $addon = BusinessAddon::query()->create([
            ...$this->addonAttributes($validated),
            'slug' => $this->uniqueSlug(BusinessAddon::class, 'business-addon', $validated['slug'] ?? null, (string) $validated['name']),
        ]);

        $audit->log('admin.business_addon_created', $request->user(), $addon, [
            'name' => $addon->name,
            'effect_key' => $addon->effect_key,
        ]);

        return response()->json([
            'data' => (new BusinessAddonResource($addon->refresh()))->resolve($request),
        ], 201);
    }

    public function updateAddon(Request $request, BusinessAddon $addon, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateAddon($request, false, $addon);
        $attributes = $this->addonAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniqueSlug(BusinessAddon::class, 'business-addon', $validated['slug'], $addon->name, $addon->id);
        }

        $addon->fill($attributes)->save();

        $audit->log('admin.business_addon_updated', $request->user(), $addon, [
            'fields' => array_keys($attributes),
        ]);

        return response()->json([
            'data' => (new BusinessAddonResource($addon->refresh()))->resolve($request),
        ]);
    }

    public function addonStatus(Request $request, BusinessAddon $addon, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'pause'])],
        ]);

        $addon->forceFill(['is_active' => $validated['action'] === 'activate'])->save();

        $audit->log('admin.business_addon_'.$validated['action'], $request->user(), $addon);

        return response()->json([
            'data' => (new BusinessAddonResource($addon))->resolve($request),
        ]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'active', 'expiring', 'cancelled', 'expired'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 40);

        $subscriptions = $this->subscriptionQuery($validated)
            ->with(['plan', 'vendor', 'user'])
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $subscriptions
                ->map(fn (BusinessSubscription $subscription) => (new BusinessSubscriptionResource($subscription))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $subscriptions->count() === $limit ? $subscriptions->last()->id : null,
            ],
        ]);
    }

    public function subscriptionAction(
        Request $request,
        BusinessSubscription $subscription,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['auto_renew_on', 'auto_renew_off', 'cancel', 'resume', 'extend', 'expire'])],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $subscription->loadMissing('vendor');

        switch ($validated['action']) {
            case 'auto_renew_on':
                $subscription->forceFill(['auto_renew' => true, 'renewal_failures' => 0])->save();
                break;
            case 'auto_renew_off':
                $subscription->forceFill(['auto_renew' => false])->save();
                break;
            case 'cancel':
                $subscription->forceFill([
                    'cancelled_at' => now(),
                    'auto_renew' => false,
                ])->save();
                break;
            case 'resume':
                $subscription->forceFill([
                    'cancelled_at' => null,
                    'auto_renew' => true,
                ])->save();
                break;
            case 'expire':
                $subscription->forceFill([
                    'status' => BusinessSubscription::STATUS_EXPIRED,
                    'ends_at' => now(),
                    'auto_renew' => false,
                ])->save();
                break;
            default:
                $days = (int) ($validated['days'] ?? 30);
                $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                    ? $subscription->ends_at->copy()
                    : now();

                $subscription->forceFill([
                    'status' => BusinessSubscription::STATUS_ACTIVE,
                    'ends_at' => $base->addDays($days),
                ])->save();
                break;
        }

        if ($subscription->vendor !== null) {
            $accounts->syncVerified($subscription->vendor);
        }

        $audit->log('admin.business_subscription_'.$validated['action'], $request->user(), $subscription, [
            'vendor_id' => $subscription->vendor_id,
            'days' => $validated['days'] ?? null,
        ]);

        return response()->json([
            'data' => (new BusinessSubscriptionResource(
                $subscription->refresh()->load('plan'),
            ))->resolve($request),
        ]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'active', 'expiring', 'cancelled', 'expired'])],
        ]);

        $rows = $this->subscriptionQuery($validated)
            ->with(['plan', 'vendor', 'user'])
            ->latest('id')
            ->cursor()
            ->map(fn (BusinessSubscription $subscription) => [
                $subscription->id,
                $subscription->vendor?->name,
                $subscription->user?->displayName(),
                $subscription->plan?->name,
                $subscription->status,
                $subscription->price_paid,
                $subscription->currency,
                $subscription->auto_renew ? 'yes' : 'no',
                $subscription->renewal_count,
                optional($subscription->starts_at)->toDateTimeString(),
                optional($subscription->ends_at)->toDateTimeString(),
                optional($subscription->cancelled_at)->toDateTimeString(),
                optional($subscription->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.business_subscriptions_exported', $request->user(), null, $validated);

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, Csv::row([
                'ID',
                'Vendor',
                'Owner',
                'Plan',
                'Status',
                'Price paid',
                'Currency',
                'Auto-renew',
                'Renewals',
                'Starts',
                'Ends',
                'Cancelled',
                'Created',
            ]));

            foreach ($rows as $row) {
                fputcsv($handle, Csv::row($row));
            }

            fclose($handle);
        }, 'atutu-business-subscriptions-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function subscriptionQuery(array $filters): Builder
    {
        $status = $filters['status'] ?? 'all';
        $search = trim((string) ($filters['q'] ?? ''));

        return BusinessSubscription::query()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->whereHas('vendor', fn (Builder $builder) => $builder
                    ->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term))
                    ->orWhereHas('user', fn (Builder $builder) => $builder
                        ->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term));
            }))
            ->when(isset($filters['before_id']), fn (Builder $query) => $query
                ->where('id', '<', (int) $filters['before_id']))
            ->when($status === 'active', fn (Builder $query) => $query
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->where('ends_at', '>', now()))
            ->when($status === 'expiring', fn (Builder $query) => $query
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->whereBetween('ends_at', [now(), now()->addDays(7)]))
            ->when($status === 'cancelled', fn (Builder $query) => $query
                ->whereNotNull('cancelled_at')
                ->where('status', BusinessSubscription::STATUS_ACTIVE))
            ->when($status === 'expired', fn (Builder $query) => $query
                ->where('status', BusinessSubscription::STATUS_EXPIRED))
            ->latest('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePlan(Request $request, bool $creating, ?BusinessPlan $plan = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:140', Rule::unique('business_plans', 'slug')->ignore($plan?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => [$required, 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'duration_days' => [$required, 'integer', 'min:1', 'max:3650'],
            'max_products' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'broadcast_monthly_limit' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'verified_badge' => ['nullable', 'boolean'],
            'analytics' => ['nullable', 'boolean'],
            'channel_slots' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'perks' => ['nullable', 'array'],
            'perks.*' => ['string', 'max:160'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function planAttributes(array $validated): array
    {
        $attributes = [];

        foreach ([
            'name',
            'description',
            'price',
            'currency',
            'duration_days',
            'max_products',
            'broadcast_monthly_limit',
            'verified_badge',
            'analytics',
            'channel_slots',
            'perks',
            'position',
            'is_active',
        ] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        $attributes['verified_badge'] = (bool) ($attributes['verified_badge'] ?? false);
        $attributes['analytics'] = (bool) ($attributes['analytics'] ?? false);
        $attributes['is_active'] = (bool) ($attributes['is_active'] ?? true);

        if (array_key_exists('max_products', $attributes)) {
            $attributes['max_products'] = $attributes['max_products'] === null
                ? null
                : (int) $attributes['max_products'];
        }

        $attributes['currency'] = strtoupper((string) ($attributes['currency'] ?? config('atutu.business_accounts.currency', 'MMK')));

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAddon(Request $request, bool $creating, ?BusinessAddon $addon = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:140', Rule::unique('business_addons', 'slug')->ignore($addon?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => [$required, 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'duration_days' => [$required, 'integer', 'min:1', 'max:3650'],
            'effect_key' => [$required, Rule::in(BusinessAddon::EFFECTS)],
            'effect_value' => [$required, 'integer', 'min:0', 'max:1000000'],
            'perks' => ['nullable', 'array'],
            'perks.*' => ['string', 'max:160'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function addonAttributes(array $validated): array
    {
        $attributes = [];

        foreach ([
            'name',
            'description',
            'price',
            'currency',
            'duration_days',
            'effect_key',
            'effect_value',
            'perks',
            'position',
            'is_active',
        ] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        $attributes['is_active'] = (bool) ($attributes['is_active'] ?? true);
        $attributes['currency'] = strtoupper((string) ($attributes['currency'] ?? config('atutu.business_accounts.currency', 'MMK')));

        return $attributes;
    }

    private function uniqueSlug(
        string $model,
        string $fallback,
        ?string $slug,
        string $name,
        ?int $ignoreId = null,
    ): string {
        $base = Str::slug($slug !== null && trim($slug) !== '' ? $slug : $name);

        if ($base === '') {
            $base = $fallback;
        }

        $candidate = $base;
        $suffix = 2;

        while ($model::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}
