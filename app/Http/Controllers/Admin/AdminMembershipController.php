<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Memberships\Http\Controllers\MembershipController;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Memberships\Services\MembershipService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMembershipController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $currentSubscriptions = MembershipSubscription::query()->current()->with('plan')->get();

        $stats = [
            'plans' => MembershipPlan::query()->count(),
            'active_plans' => MembershipPlan::query()->where('is_active', true)->count(),
            'members' => $currentSubscriptions->count(),
            'cancelled' => MembershipSubscription::query()->whereNotNull('cancelled_at')->count(),
            'expired' => MembershipSubscription::query()->where('status', MembershipSubscription::STATUS_EXPIRED)->count(),
            'revenue' => (int) MembershipSubscription::query()->sum('price_paid'),
            'mrr' => $this->monthlyRecurringValue($currentSubscriptions),
        ];

        $planBreakdown = $currentSubscriptions
            ->groupBy('membership_plan_id')
            ->map(fn ($group, $planId) => [
                'label' => $group->first()?->plan?->name ?? 'Plan #'.$planId,
                'value' => $group->count(),
            ])
            ->sortByDesc('value')
            ->values();

        $topPlans = MembershipPlan::query()
            ->withCount(['subscriptions as current_subscriptions_count' => fn ($query) => $query->current()])
            ->orderByDesc('current_subscriptions_count')
            ->ordered()
            ->limit(5)
            ->get();

        $recentSubscriptions = MembershipSubscription::query()
            ->with(['user', 'plan'])
            ->latest('id')
            ->limit(8)
            ->get();

        $series = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COUNT(*)', 14);
        $revenueSeries = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COALESCE(SUM(price_paid),0)', 14);
        $expiringSoon = $this->expiringCount(7);

        return view('admin.memberships.overview', compact(
            'stats',
            'planBreakdown',
            'topPlans',
            'recentSubscriptions',
            'series',
            'revenueSeries',
            'expiringSoon',
        ));
    }

    public function plans(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'paused'], true)) {
            $status = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'position' => 'position',
            'newest' => 'id',
            'oldest' => 'id',
            'price' => 'price',
            'members' => 'id',
        ], 'position');

        $plans = MembershipPlan::query()
            ->withCount([
                'subscriptions as current_subscriptions_count' => fn ($query) => $query->current(),
                'subscriptions as total_subscriptions_count',
            ])
            ->when($search !== '', fn (Builder $q) => $q->where('name', 'like', '%'.$search.'%'))
            ->when($status === 'active', fn (Builder $q) => $q->where('is_active', true))
            ->when($status === 'paused', fn (Builder $q) => $q->where('is_active', false))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'price', fn (Builder $q) => $q->orderByDesc('price'))
            ->when($sort === 'members', fn (Builder $q) => $q->orderByDesc('current_subscriptions_count'))
            ->when($sort === 'position', fn (Builder $q) => $q->ordered())
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'plans' => MembershipPlan::query()->count(),
            'active_plans' => MembershipPlan::query()->where('is_active', true)->count(),
            'featured' => MembershipPlan::query()->where('is_featured', true)->count(),
            'members' => MembershipSubscription::query()->current()->count(),
            'subscriptions' => MembershipSubscription::query()->count(),
            'revenue' => (int) MembershipSubscription::query()->sum('price_paid'),
        ];

        return view('admin.memberships.plans.index', compact('plans', 'search', 'status', 'sort', 'stats'));
    }

    public function exportPlans(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        $rows = MembershipPlan::query()
            ->withCount(['subscriptions as current_subscriptions_count' => fn ($query) => $query->current(), 'subscriptions as total_subscriptions_count'])
            ->when($search !== '', fn (Builder $q) => $q->where('name', 'like', '%'.$search.'%'))
            ->when($status === 'active', fn (Builder $q) => $q->where('is_active', true))
            ->when($status === 'paused', fn (Builder $q) => $q->where('is_active', false))
            ->ordered()
            ->cursor()
            ->map(fn (MembershipPlan $plan) => [
                $plan->id,
                $plan->name,
                $plan->slug,
                $plan->price,
                $plan->currency,
                $plan->duration_days,
                $plan->trialDays(),
                $plan->discount_percent,
                $plan->minSpendForDiscount(),
                $plan->maxDiscountAmount(),
                $plan->yearly_discount_percent,
                $plan->yearlyPrice(),
                $plan->tierLevel(),
                $plan->isFeatured() ? 'yes' : 'no',
                $plan->points_multiplier,
                $plan->free_shipping ? 'yes' : 'no',
                $plan->current_subscriptions_count,
                $plan->total_subscriptions_count,
                $plan->is_active ? 'active' : 'paused',
            ]);

        $audit->log('admin.membership_plans_exported', $request->user(), null, ['search' => $search]);

        return $this->csvDownload(
            'atutu-membership-plans-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Slug', 'Monthly price', 'Currency', 'Duration days', 'Trial days', 'Member discount %', 'Min spend for discount', 'Max discount amount', 'Yearly discount %', 'Yearly price', 'Tier level', 'Featured', 'Points multiplier', 'Free shipping', 'Current members', 'Total subscriptions', 'Status'],
            $rows,
        );
    }

    public function show(MembershipPlan $plan): View
    {
        $plan->loadCount([
            'subscriptions as current_subscriptions_count' => fn ($query) => $query->current(),
            'subscriptions as total_subscriptions_count',
        ]);

        $subscriptions = $plan->subscriptions()
            ->with('user')
            ->latest('id')
            ->paginate(100);

        $current = $plan->subscriptions()->current()->get();

        return view('admin.memberships.plans.show', [
            'plan' => $plan,
            'subscriptions' => $subscriptions,
            'stats' => [
                'current' => $current->count(),
                'total' => $plan->total_subscriptions_count,
                'revenue' => (int) $plan->subscriptions()->sum('price_paid'),
                'mrr' => (int) $current->sum(function (MembershipSubscription $subscription): float {
                    $days = (int) ($subscription->period_days ?: $subscription->plan?->duration_days ?: 30);

                    return $subscription->price_paid / max(1, $days) * 30;
                }),
                'expiring_7d' => $plan->subscriptions()->current()
                    ->whereNotNull('ends_at')
                    ->whereBetween('ends_at', [now(), now()->addDays(7)])
                    ->count(),
                'cancelled' => $plan->subscriptions()->whereNotNull('cancelled_at')->count(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('admin.memberships.plans.form', [
            'plan' => new MembershipPlan([
                'currency' => config('atutu.memberships.currency', 'MMK'),
                'duration_days' => 30,
                'trial_days' => 0,
                'discount_percent' => 5,
                'min_spend_for_discount' => 0,
                'max_discount_amount' => null,
                'yearly_discount_percent' => 17,
                'tier_level' => 0,
                'points_multiplier' => 1,
                'position' => 0,
                'is_active' => true,
                'is_featured' => false,
            ]),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $plan = MembershipPlan::query()->create($this->validated($request));
        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plan_created', $request->user(), $plan, [
            'name' => $plan->name,
            'price' => $plan->price,
        ]);

        return redirect()
            ->route('admin.memberships.index')
            ->with('status', 'Membership plan "'.$plan->name.'" created.');
    }

    public function edit(MembershipPlan $plan): View
    {
        return view('admin.memberships.plans.form', compact('plan'));
    }

    public function update(Request $request, MembershipPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->fill($this->validated($request, $plan))->save();
        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plan_updated', $request->user(), $plan, [
            'name' => $plan->name,
            'price' => $plan->price,
        ]);

        return redirect()
            ->route('admin.memberships.index')
            ->with('status', 'Membership plan "'.$plan->name.'" updated.');
    }

    public function destroy(Request $request, MembershipPlan $plan, AuditLogger $audit): RedirectResponse
    {
        if ($plan->subscriptions()->exists()) {
            return back()->withErrors([
                'plan' => 'This plan has subscriptions and cannot be deleted. Deactivate it instead.',
            ]);
        }

        $audit->log('admin.membership_plan_deleted', $request->user(), $plan, ['name' => $plan->name]);

        $plan->delete();
        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        return back()->with('status', 'Membership plan "'.$plan->name.'" removed.');
    }

    public function toggle(Request $request, MembershipPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->forceFill(['is_active' => ! $plan->is_active])->save();
        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plan_toggled', $request->user(), $plan, [
            'is_active' => $plan->is_active,
        ]);

        return back()->with('status', 'Membership plan "'.$plan->name.'" '.($plan->is_active ? 'activated' : 'paused').'.');
    }

    public function duplicate(Request $request, MembershipPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $copy = $plan->replicate();
        $copy->name = $plan->name.' (copy)';
        $copy->slug = $this->uniquePlanSlug($plan->slug.'-copy');
        $copy->is_active = false;
        $copy->is_featured = false;
        $copy->position = (int) MembershipPlan::query()->max('position') + 1;
        $copy->save();

        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plan_duplicated', $request->user(), $copy, [
            'source_plan_id' => $plan->id,
        ]);

        return redirect()
            ->route('admin.memberships.edit', $copy)
            ->with('status', 'Membership plan "'.$plan->name.'" duplicated. Review the copy before activating it.');
    }

    public function move(Request $request, MembershipPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $direction = $request->input('direction') === 'up' ? 'up' : 'down';

        $ordered = MembershipPlan::query()->ordered()->get()->values();
        $index = $ordered->search(fn (MembershipPlan $item) => $item->id === $plan->id);

        if ($index === false) {
            return back();
        }

        $target = $direction === 'up' ? $index - 1 : $index + 1;

        if ($target < 0 || $target >= $ordered->count()) {
            return back()->with('status', 'That plan is already at the edge of the order.');
        }

        DB::transaction(function () use ($ordered, $index, $target): void {
            $items = $ordered->all();
            [$items[$index], $items[$target]] = [$items[$target], $items[$index]];

            foreach ($items as $position => $item) {
                $item->forceFill(['position' => $position])->save();
            }
        });

        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plan_reordered', $request->user(), $plan, ['direction' => $direction]);

        return back()->with('status', 'Plan order updated.');
    }

    public function bulk(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'pause'])],
        ]);

        $ids = $this->selectedIds($request);

        if ($ids === []) {
            return back()->withErrors(['plans' => 'Select at least one plan.']);
        }

        $active = $validated['action'] === 'activate';
        $count = MembershipPlan::query()->whereIn('id', $ids)->update(['is_active' => $active]);
        Cache::forget(MembershipController::PLANS_CACHE_KEY);

        $audit->log('admin.membership_plans_bulk_updated', $request->user(), null, [
            'ids' => $ids,
            'is_active' => $active,
        ]);

        return back()->with('status', $count.' plan(s) '.($active ? 'activated' : 'paused').'.');
    }

    public function subscribers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $planFilter = (int) $request->query('plan', 0);

        if (! in_array($status, ['all', MembershipSubscription::STATUS_ACTIVE, MembershipSubscription::STATUS_CANCELLED, MembershipSubscription::STATUS_EXPIRED], true)) {
            $status = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'paid' => 'price_paid',
            'ending' => 'ends_at',
        ], 'newest');

        $subscriptions = $this->filteredSubscriptions($request, $search, $status, $planFilter)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'paid', fn (Builder $q) => $q->orderByDesc('price_paid'))
            ->when($sort === 'ending', fn (Builder $q) => $q->orderBy('ends_at'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'current' => MembershipSubscription::query()->current()->count(),
            'cancelled' => MembershipSubscription::query()->whereNotNull('cancelled_at')->count(),
            'expired' => MembershipSubscription::query()->where('status', MembershipSubscription::STATUS_EXPIRED)->count(),
            'expiring_7d' => MembershipSubscription::query()->current()
                ->whereNotNull('ends_at')
                ->whereBetween('ends_at', [now(), now()->addDays(7)])
                ->count(),
            'revenue' => (int) MembershipSubscription::query()->sum('price_paid'),
            'avg' => (int) round((float) MembershipSubscription::query()->avg('price_paid')),
            'auto_renew' => MembershipSubscription::query()->current()->where('auto_renew', true)->count(),
            'trials' => MembershipSubscription::query()->current()->where('is_trial', true)->count(),
            'in_grace' => MembershipSubscription::query()->current()
                ->whereNotNull('grace_ends_at')
                ->where('grace_ends_at', '>', now())
                ->where('ends_at', '<=', now())
                ->count(),
        ];

        $series = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COUNT(*)', 14);
        $plans = MembershipPlan::query()->ordered()->get(['id', 'name']);

        return view('admin.memberships.subscribers', compact('subscriptions', 'search', 'status', 'planFilter', 'sort', 'stats', 'series', 'plans'));
    }

    public function exportSubscribers(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $planFilter = (int) $request->query('plan', 0);

        $rows = $this->filteredSubscriptions($request, $search, $status, $planFilter)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (MembershipSubscription $subscription) => [
                $subscription->id,
                $subscription->user_id,
                $subscription->user?->displayName(),
                $subscription->user?->phone,
                $subscription->plan?->name,
                $subscription->status,
                $subscription->billing_cycle,
                $subscription->price_paid,
                $subscription->currency,
                $subscription->auto_renew ? 'yes' : 'no',
                $subscription->is_trial ? 'yes' : 'no',
                $subscription->is_comped ? 'yes' : 'no',
                optional($subscription->starts_at)->toDateTimeString(),
                optional($subscription->ends_at)->toDateTimeString(),
                optional($subscription->trial_ends_at)->toDateTimeString(),
                optional($subscription->grace_ends_at)->toDateTimeString(),
                optional($subscription->cancelled_at)->toDateTimeString(),
                optional($subscription->refunded_at)->toDateTimeString(),
            ]);

        $audit->log('admin.membership_subscribers_exported', $request->user(), null, ['status' => $status]);

        return $this->csvDownload(
            'atutu-membership-subscribers-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Member', 'Phone', 'Plan', 'Status', 'Billing', 'Paid', 'Currency', 'Auto-renew', 'Trial', 'Comped', 'Starts', 'Ends', 'Trial ends', 'Grace ends', 'Cancelled', 'Refunded'],
            $rows,
        );
    }

    public function renewals(Request $request): View
    {
        $window = $this->renewalWindow($request);
        $planFilter = (int) $request->query('plan', 0);

        $subscriptions = $this->renewalQuery($window, $planFilter)
            ->paginate(100)
            ->withQueryString();

        $cancelling = MembershipSubscription::query()
            ->with(['user', 'plan'])
            ->current()
            ->whereNotNull('cancelled_at')
            ->orderBy('ends_at')
            ->limit(10)
            ->get();

        $stats = [
            'expiring_7d' => $this->expiringCount(7),
            'expiring_30d' => $this->expiringCount(30),
            'ending_today' => MembershipSubscription::query()->current()
                ->whereNotNull('ends_at')
                ->whereBetween('ends_at', [now()->startOfDay(), now()->endOfDay()])
                ->count(),
            'cancelled' => MembershipSubscription::query()->current()->whereNotNull('cancelled_at')->count(),
            'value_at_risk' => (int) $this->renewalQuery($window, $planFilter)->sum('price_paid'),
        ];

        $plans = MembershipPlan::query()->ordered()->get(['id', 'name']);

        return view('admin.memberships.renewals', compact(
            'subscriptions',
            'window',
            'planFilter',
            'stats',
            'cancelling',
            'plans',
        ));
    }

    public function exportRenewals(Request $request, AuditLogger $audit): StreamedResponse
    {
        $window = $this->renewalWindow($request);
        $planFilter = (int) $request->query('plan', 0);

        $rows = $this->renewalQuery($window, $planFilter)
            ->cursor()
            ->map(fn (MembershipSubscription $subscription) => [
                $subscription->id,
                $subscription->user_id,
                $subscription->user?->displayName(),
                $subscription->user?->phone,
                $subscription->plan?->name,
                $subscription->price_paid,
                $subscription->currency,
                optional($subscription->starts_at)->toDateTimeString(),
                optional($subscription->ends_at)->toDateTimeString(),
                (int) ceil(now()->diffInDays($subscription->ends_at ?? now(), false)),
                $subscription->isCancelled() ? 'yes' : 'no',
            ]);

        $audit->log('admin.membership_renewals_exported', $request->user(), null, [
            'window' => $window,
            'plan' => $planFilter,
        ]);

        return $this->csvDownload(
            'atutu-membership-renewals-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Member ID', 'Member', 'Phone', 'Plan', 'Paid', 'Currency', 'Starts', 'Ends', 'Days left', 'Cancelling'],
            $rows,
        );
    }

    public function revenue(Request $request): View
    {
        $currentSubscriptions = MembershipSubscription::query()->current()->with('plan')->get();

        $perPlan = MembershipPlan::query()
            ->withCount([
                'subscriptions as current_subscriptions_count' => fn ($query) => $query->current(),
                'subscriptions as total_subscriptions_count',
            ])
            ->withSum('subscriptions as revenue_total', 'price_paid')
            ->orderByDesc('revenue_total')
            ->ordered()
            ->get();

        $byCycle = MembershipSubscription::query()
            ->selectRaw("COALESCE(billing_cycle, 'monthly') as cycle, COUNT(*) as subscriptions, COALESCE(SUM(price_paid), 0) as revenue")
            ->groupBy('cycle')
            ->orderByDesc('revenue')
            ->get();

        $revenueTotal = (int) $perPlan->sum('revenue_total');
        $yearlyRevenue = (int) ($byCycle->firstWhere('cycle', MembershipPlan::CYCLE_YEARLY)->revenue ?? 0);

        $stats = [
            'revenue' => $revenueTotal,
            'mrr' => $this->monthlyRecurringValue($currentSubscriptions),
            'members' => $currentSubscriptions->count(),
            'avg' => (int) round((float) MembershipSubscription::query()->avg('price_paid')),
            'yearly_share' => $revenueTotal > 0 ? (int) round($yearlyRevenue / $revenueTotal * 100) : 0,
        ];

        $planRevenue = $perPlan
            ->map(fn (MembershipPlan $plan) => ['label' => $plan->name, 'value' => (int) $plan->revenue_total])
            ->filter(fn (array $row) => $row['value'] > 0)
            ->values();

        $cycleRevenue = $byCycle
            ->map(fn ($row) => ['label' => ucfirst((string) $row->cycle), 'value' => (int) $row->revenue])
            ->values();

        $series = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COALESCE(SUM(price_paid),0)', 30);

        return view('admin.memberships.revenue', compact(
            'stats',
            'perPlan',
            'byCycle',
            'planRevenue',
            'cycleRevenue',
            'revenueTotal',
            'series',
        ));
    }

    public function exportRevenue(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = MembershipPlan::query()
            ->withCount([
                'subscriptions as current_subscriptions_count' => fn ($query) => $query->current(),
                'subscriptions as total_subscriptions_count',
            ])
            ->withSum('subscriptions as revenue_total', 'price_paid')
            ->orderByDesc('revenue_total')
            ->ordered()
            ->cursor()
            ->map(fn (MembershipPlan $plan) => [
                $plan->id,
                $plan->name,
                $plan->price,
                $plan->currency,
                $plan->current_subscriptions_count,
                $plan->total_subscriptions_count,
                (int) $plan->revenue_total,
            ]);

        $audit->log('admin.membership_revenue_exported', $request->user(), null);

        return $this->csvDownload(
            'atutu-membership-revenue-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Plan', 'Monthly price', 'Currency', 'Current members', 'Total subscriptions', 'Lifetime revenue'],
            $rows,
        );
    }

    public function reports(Request $request): View
    {
        $newSubscriptions = $this->applyDateRange(MembershipSubscription::query(), $request, 'created_at')->count();
        $revenue = (int) $this->applyDateRange(MembershipSubscription::query(), $request, 'created_at')->sum('price_paid');
        $cancelled = $this->applyDateRange(MembershipSubscription::query(), $request, 'created_at')
            ->whereNotNull('cancelled_at')
            ->count();

        $stats = [
            'new' => $newSubscriptions,
            'revenue' => $revenue,
            'avg' => $newSubscriptions > 0 ? (int) round($revenue / $newSubscriptions) : 0,
            'cancelled' => $cancelled,
            'churn' => $newSubscriptions > 0 ? (int) round($cancelled / $newSubscriptions * 100) : 0,
            'expiring_30d' => $this->expiringCount(30),
            'members' => MembershipSubscription::query()->current()->count(),
        ];

        $series = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COUNT(*)', 30);
        $revenueSeries = $this->dailySeries($request, 'membership_subscriptions', 'created_at', 'COALESCE(SUM(price_paid),0)', 30);

        $perPlan = MembershipPlan::query()
            ->withCount([
                'subscriptions as range_subscriptions_count' => fn (Builder $query) => $this->applyDateRange($query, $request, 'created_at'),
                'subscriptions as current_subscriptions_count' => fn (Builder $query) => $query->current(),
            ])
            ->withSum(
                ['subscriptions as range_revenue' => fn (Builder $query) => $this->applyDateRange($query, $request, 'created_at')],
                'price_paid',
            )
            ->ordered()
            ->get();

        $totalRangeRevenue = (int) $perPlan->sum('range_revenue');

        return view('admin.memberships.reports', compact(
            'stats',
            'series',
            'revenueSeries',
            'perPlan',
            'totalRangeRevenue',
        ));
    }

    public function exportReports(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = MembershipPlan::query()
            ->withCount([
                'subscriptions as range_subscriptions_count' => fn (Builder $query) => $this->applyDateRange($query, $request, 'created_at'),
                'subscriptions as current_subscriptions_count' => fn (Builder $query) => $query->current(),
            ])
            ->withSum(
                ['subscriptions as range_revenue' => fn (Builder $query) => $this->applyDateRange($query, $request, 'created_at')],
                'price_paid',
            )
            ->ordered()
            ->cursor()
            ->map(fn (MembershipPlan $plan) => [
                $plan->id,
                $plan->name,
                $plan->range_subscriptions_count,
                (int) $plan->range_revenue,
                $plan->current_subscriptions_count,
                $plan->range_subscriptions_count > 0
                    ? (int) round((int) $plan->range_revenue / $plan->range_subscriptions_count)
                    : 0,
            ]);

        $audit->log('admin.membership_reports_exported', $request->user(), null, [
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]);

        return $this->csvDownload(
            'atutu-membership-report-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Plan', 'New subscriptions', 'Revenue', 'Current members', 'Average paid'],
            $rows,
        );
    }

    /**
     * @return Builder<MembershipSubscription>
     */
    private function filteredSubscriptions(Request $request, string $search, string $status, int $planFilter): Builder
    {
        $query = MembershipSubscription::query()
            ->with(['user', 'plan'])
            ->when($status === MembershipSubscription::STATUS_ACTIVE, fn (Builder $q) => $q->current())
            ->when($status === MembershipSubscription::STATUS_CANCELLED, fn (Builder $q) => $q->whereNotNull('cancelled_at'))
            ->when($status === MembershipSubscription::STATUS_EXPIRED, fn (Builder $q) => $q->where('status', MembershipSubscription::STATUS_EXPIRED))
            ->when($planFilter > 0, fn (Builder $q) => $q->where('membership_plan_id', $planFilter))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('user', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%');
                    });

                    if (ctype_digit($search)) {
                        $query->orWhere('user_id', (int) $search)
                            ->orWhere('id', (int) $search);
                    }
                });
            });

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function cancelSubscription(
        Request $request,
        MembershipSubscription $subscription,
        AuditLogger $audit,
    ): RedirectResponse {
        if ($subscription->isCurrent() && ! $subscription->isCancelled()) {
            $subscription->forceFill(['cancelled_at' => now()])->save();

            $audit->log('admin.membership_cancelled', $request->user(), $subscription, [
                'user_id' => $subscription->user_id,
                'plan_id' => $subscription->membership_plan_id,
            ]);
        }

        return back()->with('status', 'Membership #'.$subscription->id.' will end after its paid period.');
    }

    public function extend(
        Request $request,
        MembershipSubscription $subscription,
        MembershipService $memberships,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
        ]);

        $memberships->extend($subscription, (int) $validated['days']);

        $audit->log('admin.membership_extended', $request->user(), $subscription, [
            'days' => (int) $validated['days'],
            'ends_at' => $subscription->refresh()->ends_at?->toDateTimeString(),
        ]);

        return back()->with('status', 'Membership #'.$subscription->id.' extended by '.$validated['days'].' day(s).');
    }

    public function grant(
        Request $request,
        MembershipService $memberships,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'billing_cycle' => ['required', Rule::in(MembershipPlan::billingCycles())],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $user = User::query()->findOrFail($validated['user_id']);
        $plan = MembershipPlan::query()->findOrFail($validated['membership_plan_id']);

        $subscription = $memberships->grant(
            $user,
            $plan,
            $validated['billing_cycle'],
            isset($validated['days']) ? (int) $validated['days'] : null,
            $request->user(),
        );

        $audit->log('admin.membership_granted', $request->user(), $subscription, [
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'billing_cycle' => $validated['billing_cycle'],
            'days' => $subscription->period_days,
        ]);

        return back()->with('status', 'Granted '.$plan->name.' to '.$user->displayName().'.');
    }

    public function refund(
        Request $request,
        MembershipSubscription $subscription,
        MembershipService $memberships,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if ($subscription->isRefunded()) {
            return back()->withErrors(['subscription' => 'This subscription has already been refunded.']);
        }

        if ($subscription->price_paid <= 0) {
            return back()->withErrors(['subscription' => 'This subscription was not paid, so there is nothing to refund.']);
        }

        $memberships->refund($subscription, $request->user(), $validated['reason'] ?? null);

        $audit->log('admin.membership_refunded', $request->user(), $subscription, [
            'amount' => $subscription->price_paid,
            'user_id' => $subscription->user_id,
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', 'Membership #'.$subscription->id.' refunded to the member wallet.');
    }

    public function forceExpire(
        Request $request,
        MembershipSubscription $subscription,
        MembershipService $memberships,
        AuditLogger $audit,
    ): RedirectResponse {
        $memberships->forceExpire($subscription);

        $audit->log('admin.membership_force_expired', $request->user(), $subscription, [
            'user_id' => $subscription->user_id,
        ]);

        return back()->with('status', 'Membership #'.$subscription->id.' expired.');
    }

    public function toggleAutoRenew(
        Request $request,
        MembershipSubscription $subscription,
        MembershipService $memberships,
        AuditLogger $audit,
    ): RedirectResponse {
        $subscription = $memberships->setAutoRenew($subscription, ! $subscription->auto_renew);

        $audit->log('admin.membership_auto_renew_toggled', $request->user(), $subscription, [
            'auto_renew' => (bool) $subscription->auto_renew,
        ]);

        return back()->with('status', 'Auto-renew '.($subscription->auto_renew ? 'enabled' : 'disabled').' for membership #'.$subscription->id.'.');
    }

    private function uniquePlanSlug(string $base): string
    {
        $slug = Str::slug($base) ?: 'membership-plan';
        $candidate = $slug;
        $suffix = 2;

        while (MembershipPlan::query()->where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function renewalWindow(Request $request): int
    {
        $window = (int) $request->query('window', 30);

        return in_array($window, [7, 14, 30, 60], true) ? $window : 30;
    }

    /**
     * @return Builder<MembershipSubscription>
     */
    private function renewalQuery(int $days, int $planFilter): Builder
    {
        return MembershipSubscription::query()
            ->with(['user', 'plan'])
            ->current()
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [now(), now()->addDays($days)])
            ->when($planFilter > 0, fn (Builder $query) => $query->where('membership_plan_id', $planFilter))
            ->orderBy('ends_at');
    }

    private function expiringCount(int $days): int
    {
        return MembershipSubscription::query()
            ->current()
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [now(), now()->addDays($days)])
            ->count();
    }

    private function monthlyRecurringValue(Collection $subscriptions): int
    {
        return (int) $subscriptions->sum(function (MembershipSubscription $subscription): float {
            $days = (int) ($subscription->period_days ?: $subscription->plan?->duration_days ?: 30);

            return $subscription->price_paid / max(1, $days) * 30;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?MembershipPlan $plan = null): array
    {
        $request->merge([
            'slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name'))),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:140', Rule::unique('membership_plans', 'slug')->ignore($plan?->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['required', 'string', 'size:3'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'discount_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'min_spend_for_discount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'max_discount_amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'yearly_discount_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'tier_level' => ['nullable', 'integer', 'min:0', 'max:100'],
            'free_shipping' => ['nullable', 'boolean'],
            'points_multiplier' => ['required', 'numeric', 'min:0', 'max:10'],
            'perks' => ['nullable', 'string', 'max:2000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('yearly_discount_percent', $validated)) {
            $validated['yearly_discount_percent'] = (int) ($validated['yearly_discount_percent'] ?? 0);
        }

        $validated['free_shipping'] = (bool) ($validated['free_shipping'] ?? false);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['is_featured'] = (bool) ($validated['is_featured'] ?? false);
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['trial_days'] = (int) ($validated['trial_days'] ?? 0);
        $validated['min_spend_for_discount'] = (int) ($validated['min_spend_for_discount'] ?? 0);
        $validated['tier_level'] = (int) ($validated['tier_level'] ?? 0);
        $validated['max_discount_amount'] = isset($validated['max_discount_amount']) && $validated['max_discount_amount'] !== ''
            ? (int) $validated['max_discount_amount']
            : null;
        $validated['points_multiplier'] = (float) $validated['points_multiplier'];
        $validated['currency'] = strtoupper($validated['currency']);
        $validated['perks'] = collect(preg_split('/\r\n|\r|\n/', (string) ($validated['perks'] ?? '')))
            ->map(fn (string $perk) => trim($perk))
            ->filter()
            ->values()
            ->all();

        return $validated;
    }
}
