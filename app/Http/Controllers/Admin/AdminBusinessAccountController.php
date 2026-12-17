<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminBusinessAccountController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = $this->stats();

        $expiringSubscribers = BusinessSubscription::query()
            ->where('status', BusinessSubscription::STATUS_ACTIVE)
            ->whereBetween('ends_at', [now(), now()->copy()->addDays(7)])
            ->with(['plan', 'vendor', 'user'])
            ->orderBy('ends_at')
            ->limit(8)
            ->get();

        $latestSubscribers = BusinessSubscription::query()
            ->with(['plan', 'vendor', 'user'])
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.business.index', [
            'stats' => $stats,
            'series' => $this->revenueSeries($request),
            'segments' => $this->planSegments(BusinessPlan::query()->ordered()->get()),
            'expiringSubscribers' => $expiringSubscribers,
            'latestSubscribers' => $latestSubscribers,
        ]);
    }

    public function plans(Request $request): View
    {
        $plans = BusinessPlan::query()->ordered()->get();

        $editingPlan = $request->filled('edit_plan')
            ? $plans->firstWhere('id', (int) $request->query('edit_plan'))
            : null;

        return view('admin.business.plans', [
            'plans' => $plans,
            'editingPlan' => $editingPlan,
            'segments' => $this->planSegments($plans),
            'stats' => $this->stats(),
        ]);
    }

    public function addons(Request $request): View
    {
        $addons = BusinessAddon::query()->ordered()->get();

        $editingAddon = $request->filled('edit_addon')
            ? $addons->firstWhere('id', (int) $request->query('edit_addon'))
            : null;

        $activePurchases = BusinessAddonPurchase::query()
            ->current()
            ->selectRaw('business_addon_id, COUNT(*) as total')
            ->groupBy('business_addon_id')
            ->pluck('total', 'business_addon_id');

        return view('admin.business.addons', [
            'addons' => $addons,
            'editingAddon' => $editingAddon,
            'activePurchases' => $activePurchases,
            'stats' => $this->stats(),
        ]);
    }

    public function purchases(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...BusinessAddonPurchase::STATUSES], true)) {
            $status = 'all';
        }

        $purchases = BusinessAddonPurchase::query()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->whereHas('vendor', fn (Builder $builder) => $builder
                    ->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term))
                    ->orWhereHas('user', fn (Builder $builder) => $builder
                        ->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term))
                    ->orWhereHas('addon', fn (Builder $builder) => $builder
                        ->where('name', 'like', $term)
                        ->orWhere('slug', 'like', $term));
            }))
            ->when($status === 'active', fn (Builder $query) => $query->current())
            ->when($status !== 'all' && $status !== 'active', fn (Builder $query) => $query
                ->where('status', $status))
            ->with(['addon', 'vendor', 'user'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.business.purchases', [
            'purchases' => $purchases,
            'search' => $search,
            'status' => $status,
            'stats' => $this->stats(),
        ]);
    }

    public function subscribers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'expiring', 'cancelled', 'expired'], true)) {
            $status = 'all';
        }

        $subscriptions = $this->subscriptionQuery($search, $status)
            ->with(['plan', 'vendor', 'user'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.business.subscribers', [
            'subscriptions' => $subscriptions,
            'search' => $search,
            'status' => $status,
            'stats' => $this->stats(),
        ]);
    }

    public function broadcasts(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...BusinessBroadcast::STATUSES], true)) {
            $status = 'all';
        }

        $broadcasts = BusinessBroadcast::query()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->where('title', 'like', $term)
                    ->orWhereHas('vendor', fn (Builder $builder) => $builder->where('name', 'like', $term))
                    ->orWhereHas('user', fn (Builder $builder) => $builder
                        ->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term));
            }))
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->with(['vendor', 'user'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.business.broadcasts', [
            'broadcasts' => $broadcasts,
            'search' => $search,
            'status' => $status,
            'stats' => $this->stats(),
        ]);
    }

    /**
     * @return array<string, int|string>
     */
    private function stats(): array
    {
        $now = now();
        $completed = Payment::query()
            ->where('status', Payment::STATUS_SUCCEEDED)
            ->whereIn('subject_type', [BusinessSubscription::class, BusinessAddonPurchase::class]);

        return [
            'active' => BusinessSubscription::query()
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->where('ends_at', '>', $now)
                ->count(),
            'expiring' => BusinessSubscription::query()
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->whereBetween('ends_at', [$now, $now->copy()->addDays(7)])
                ->count(),
            'expired' => BusinessSubscription::query()
                ->where('status', BusinessSubscription::STATUS_EXPIRED)
                ->count(),
            'cancelled' => BusinessSubscription::query()
                ->whereNotNull('cancelled_at')
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->count(),
            'auto_renew' => BusinessSubscription::query()
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->where('auto_renew', true)
                ->count(),
            'plans' => BusinessPlan::query()->count(),
            'active_plans' => BusinessPlan::query()->where('is_active', true)->count(),
            'addons' => BusinessAddon::query()->count(),
            'active_addons' => BusinessAddon::query()->where('is_active', true)->count(),
            'addon_purchases' => BusinessAddonPurchase::query()->current()->count(),
            'addon_purchases_expiring' => BusinessAddonPurchase::query()
                ->current()
                ->whereBetween('ends_at', [$now, $now->copy()->addDays(7)])
                ->count(),
            'addon_revenue' => (int) Payment::query()
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->where('subject_type', BusinessAddonPurchase::class)
                ->sum('amount'),
            'broadcasts_sent' => BusinessBroadcast::query()
                ->where('status', BusinessBroadcast::STATUS_SENT)
                ->where('sent_at', '>=', $now->copy()->startOfMonth())
                ->count(),
            'broadcasts_scheduled' => BusinessBroadcast::query()
                ->where('status', BusinessBroadcast::STATUS_SCHEDULED)
                ->count(),
            'broadcasts_draft' => BusinessBroadcast::query()
                ->where('status', BusinessBroadcast::STATUS_DRAFT)
                ->count(),
            'broadcasts_failed' => BusinessBroadcast::query()
                ->where('status', BusinessBroadcast::STATUS_FAILED)
                ->count(),
            'revenue' => (int) (clone $completed)->sum('amount'),
            'revenue_30d' => (int) (clone $completed)
                ->where('created_at', '>=', $now->copy()->subDays(30))
                ->sum('amount'),
            'currency' => (string) config('atutu.business_accounts.currency', 'MMK'),
        ];
    }

    /**
     * @param  Collection<int, BusinessPlan>  $plans
     * @return array<string, int>
     */
    private function planSegments(Collection $plans): array
    {
        $segments = [];

        foreach ($plans as $plan) {
            $segments[$plan->name] = BusinessSubscription::query()
                ->where('business_plan_id', $plan->id)
                ->where('status', BusinessSubscription::STATUS_ACTIVE)
                ->where('ends_at', '>', now())
                ->count();
        }

        return $segments;
    }

    /**
     * @return list<array{label: string, value: int}>
     */
    private function revenueSeries(Request $request): array
    {
        return $this->dailySeries(
            $request,
            'payments',
            'created_at',
            'SUM(amount)',
            14,
            fn ($query) => $query
                ->where('status', Payment::STATUS_SUCCEEDED)
                ->whereIn('subject_type', [BusinessSubscription::class, BusinessAddonPurchase::class]),
        );
    }

    public function storePlan(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validatePlan($request, true);

        $plan = BusinessPlan::query()->create([
            ...$this->planAttributes($validated),
            'slug' => $this->uniquePlanSlug($validated['slug'] ?? null, (string) $validated['name']),
        ]);

        $audit->log('admin.business_plan_created', $request->user(), $plan, [
            'name' => $plan->name,
            'price' => $plan->price,
        ]);

        return redirect()
            ->route('admin.business.plans.index')
            ->with('status', 'Created "'.$plan->name.'".');
    }

    public function updatePlan(
        Request $request,
        BusinessPlan $plan,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $this->validatePlan($request, false, $plan);

        $attributes = $this->planAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniquePlanSlug($validated['slug'], $plan->name, $plan->id);
        }

        $plan->fill($attributes)->save();

        $audit->log('admin.business_plan_updated', $request->user(), $plan, [
            'fields' => array_keys($attributes),
        ]);

        return redirect()
            ->route('admin.business.plans.index')
            ->with('status', 'Saved "'.$plan->name.'".');
    }

    public function togglePlan(Request $request, BusinessPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->forceFill(['is_active' => ! $plan->is_active])->save();

        $audit->log('admin.business_plan_toggled', $request->user(), $plan, [
            'is_active' => $plan->is_active,
        ]);

        return back()->with('status', ($plan->is_active ? 'Activated ' : 'Paused ').'"'.$plan->name.'".');
    }

    public function storeAddon(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateAddon($request, true);

        $addon = BusinessAddon::query()->create([
            ...$this->addonAttributes($validated),
            'slug' => $this->uniqueAddonSlug($validated['slug'] ?? null, (string) $validated['name']),
        ]);

        $audit->log('admin.business_addon_created', $request->user(), $addon, [
            'name' => $addon->name,
            'effect_key' => $addon->effect_key,
        ]);

        return redirect()
            ->route('admin.business.addons.index')
            ->with('status', 'Created "'.$addon->name.'".');
    }

    public function updateAddon(
        Request $request,
        BusinessAddon $addon,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $this->validateAddon($request, false, $addon);

        $attributes = $this->addonAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniqueAddonSlug($validated['slug'], $addon->name, $addon->id);
        }

        $addon->fill($attributes)->save();

        $audit->log('admin.business_addon_updated', $request->user(), $addon, [
            'fields' => array_keys($attributes),
        ]);

        return redirect()
            ->route('admin.business.addons.index')
            ->with('status', 'Saved "'.$addon->name.'".');
    }

    public function toggleAddon(Request $request, BusinessAddon $addon, AuditLogger $audit): RedirectResponse
    {
        $addon->forceFill(['is_active' => ! $addon->is_active])->save();

        $audit->log('admin.business_addon_toggled', $request->user(), $addon, [
            'is_active' => $addon->is_active,
        ]);

        return back()->with('status', ($addon->is_active ? 'Activated ' : 'Paused ').'"'.$addon->name.'".');
    }

    public function subscriptionStatus(
        Request $request,
        BusinessSubscription $subscription,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['auto_renew_on', 'auto_renew_off', 'cancel', 'resume', 'extend', 'expire'])],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $subscription->loadMissing('vendor');

        switch ($validated['action']) {
            case 'auto_renew_on':
                $subscription->forceFill(['auto_renew' => true, 'renewal_failures' => 0])->save();
                $message = 'Auto-renew enabled.';
                break;
            case 'auto_renew_off':
                $subscription->forceFill(['auto_renew' => false])->save();
                $message = 'Auto-renew disabled.';
                break;
            case 'cancel':
                $subscription->forceFill([
                    'cancelled_at' => now(),
                    'auto_renew' => false,
                ])->save();
                $message = 'Cancellation scheduled for the end of the period.';
                break;
            case 'resume':
                $subscription->forceFill([
                    'cancelled_at' => null,
                    'auto_renew' => true,
                ])->save();
                $message = 'Cancellation withdrawn.';
                break;
            case 'expire':
                $subscription->forceFill([
                    'status' => BusinessSubscription::STATUS_EXPIRED,
                    'ends_at' => now(),
                    'auto_renew' => false,
                ])->save();
                $message = 'Subscription expired.';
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
                $message = 'Extended by '.$days.' day(s).';
                break;
        }

        if ($subscription->vendor !== null) {
            $accounts->syncVerified($subscription->vendor);
        }

        $audit->log('admin.business_subscription_'.$validated['action'], $request->user(), $subscription, [
            'vendor_id' => $subscription->vendor_id,
            'ends_at' => optional($subscription->fresh()->ends_at)->toIso8601String(),
        ]);

        return back()->with('status', $message);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'expiring', 'cancelled', 'expired'], true)) {
            $status = 'all';
        }

        $rows = $this->subscriptionQuery($search, $status)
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
                $subscription->proration_credit,
                optional($subscription->starts_at)->toDateTimeString(),
                optional($subscription->ends_at)->toDateTimeString(),
                optional($subscription->cancelled_at)->toDateTimeString(),
                optional($subscription->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.business_subscriptions_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
        ]);

        return $this->csvDownload(
            'atutu-business-subscriptions-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Vendor',
                'Owner',
                'Plan',
                'Status',
                'Price paid',
                'Currency',
                'Auto-renew',
                'Renewals',
                'Proration credit',
                'Starts',
                'Ends',
                'Cancelled',
                'Created',
            ],
            $rows,
        );
    }

    private function subscriptionQuery(string $search, string $status): Builder
    {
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
                ->where('status', BusinessSubscription::STATUS_EXPIRED));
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
            'perks' => ['nullable', 'string', 'max:2000'],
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

        if (array_key_exists('perks', $validated)) {
            $attributes['perks'] = $this->perks($validated['perks'] ?? null);
        }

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
            'perks' => ['nullable', 'string', 'max:2000'],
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
            'position',
            'is_active',
        ] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        $attributes['is_active'] = (bool) ($attributes['is_active'] ?? true);
        $attributes['currency'] = strtoupper((string) ($attributes['currency'] ?? config('atutu.business_accounts.currency', 'MMK')));

        if (array_key_exists('perks', $validated)) {
            $attributes['perks'] = $this->perks($validated['perks'] ?? null);
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function perks(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        return collect(preg_split('/\r\n|\r|\n/', $value) ?: [])
            ->map(fn ($perk) => trim((string) $perk))
            ->filter(fn (string $perk) => $perk !== '')
            ->take(20)
            ->values()
            ->all();
    }

    private function uniquePlanSlug(?string $slug, string $name, ?int $ignoreId = null): string
    {
        return $this->uniqueSlug(BusinessPlan::class, 'business-plan', $slug, $name, $ignoreId);
    }

    private function uniqueAddonSlug(?string $slug, string $name, ?int $ignoreId = null): string
    {
        return $this->uniqueSlug(BusinessAddon::class, 'business-addon', $slug, $name, $ignoreId);
    }

    private function uniqueSlug(
        string $model,
        string $fallback,
        ?string $slug,
        string $name,
        ?int $ignoreId,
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
}
