<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudPlan;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The operator's side of the locker: what the product costs, who is holding bytes,
 * which paid windows are running, and the manual actions a support conversation ends
 * with — a grant, an extension, a refund.
 *
 * Nothing here decides policy. Every number comes from config('atutu.cloud.*') or from
 * the same service the member-facing API uses, so the console can never show a figure
 * the app would contradict.
 */
class AdminCloudController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, CloudQuotaService $quota): View
    {
        $current = CloudSubscription::query()->current()->get();

        $stats = [
            'members_storing' => (int) CloudUsage::query()->where('locker_bytes', '>', 0)->count(),
            'files' => (int) CloudFile::query()->whereIn('status', CloudFile::COUNTED_STATUSES)->count(),
            'bytes' => (int) CloudFile::query()->whereIn('status', CloudFile::COUNTED_STATUSES)->sum('bytes'),
            'trash_bytes' => (int) CloudFile::query()->where('status', CloudFile::STATUS_TRASHED)->sum('bytes'),
            'purged_files' => (int) CloudFile::query()->where('status', CloudFile::STATUS_PURGED)->count(),
            'paying_members' => $current->pluck('user_id')->unique()->count(),
            'gb_sold' => (int) $current->sum('gigabytes'),
            'revenue' => (int) CloudSubscription::query()->paid()->sum('price_paid'),
            'mrr' => $this->monthlyRecurringValue($current),
            'over_quota' => (int) CloudUsage::query()->whereNotNull('over_since')->count(),
        ];

        $kindBreakdown = CloudFile::query()
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->groupBy('kind')
            ->selectRaw('kind, COUNT(*) as files, COALESCE(SUM(bytes),0) as bytes')
            ->orderByDesc('bytes')
            ->get()
            ->map(fn (CloudFile $row): array => [
                'label' => ucfirst((string) $row->kind).' · '.number_format($row->files),
                'value' => (int) $row->bytes,
            ])
            ->all();

        $sourceBreakdown = CloudFile::query()
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->groupBy('source')
            ->selectRaw('source, COUNT(*) as files, COALESCE(SUM(bytes),0) as bytes')
            ->orderByDesc('bytes')
            ->get()
            ->map(fn (CloudFile $row): array => [
                'label' => (string) $row->source.' · '.number_format($row->files),
                'value' => (int) $row->bytes,
            ])
            ->all();

        return view('admin.cloud.overview', [
            'stats' => $stats,
            'quota' => $quota,
            'kindBreakdown' => $kindBreakdown,
            'sourceBreakdown' => $sourceBreakdown,
            'topConsumers' => $this->topConsumers(),
            'series' => $this->dailySeries($request, 'cloud_subscriptions', 'created_at', 'COUNT(*)', 14),
            'revenueSeries' => $this->dailySeries($request, 'cloud_subscriptions', 'created_at', 'COALESCE(SUM(price_paid),0)', 14),
            'expiringSoon' => CloudSubscription::query()->current()
                ->whereNotNull('ends_at')
                ->whereBetween('ends_at', [now(), now()->addDays(7)])
                ->with(['user', 'plan'])
                ->orderBy('ends_at')
                ->limit(8)
                ->get(),
            'overQuota' => CloudUsage::query()->whereNotNull('over_since')
                ->with('user')
                ->orderByDesc('over_since')
                ->limit(8)
                ->get(),
        ]);
    }

    public function plans(): View
    {
        return view('admin.cloud.plans', [
            'plans' => CloudPlan::query()->withCount('subscriptions')->orderBy('position')->orderBy('id')->get(),
            'rate' => (int) config('atutu.cloud.price_per_gb_monthly', 6000),
            'currency' => (string) config('atutu.cloud.currency', 'ATT'),
        ]);
    }

    public function createPlan(): View
    {
        return view('admin.cloud.plan-form', [
            'plan' => new CloudPlan([
                'gigabytes' => 1,
                'currency' => (string) config('atutu.cloud.currency', 'ATT'),
                'position' => (int) CloudPlan::query()->max('position') + 1,
            ]),
        ]);
    }

    public function storePlan(Request $request, AuditLogger $audit): RedirectResponse
    {
        $plan = CloudPlan::query()->create($this->validatedPlan($request));

        $audit->log('admin.cloud_plan_created', $request->user(), $plan, [
            'name' => $plan->name,
            'gigabytes' => $plan->gigabytes,
            'price_monthly' => $plan->price_monthly,
        ]);

        return redirect()
            ->route('admin.cloud.plans')
            ->with('status', 'Storage pack "'.$plan->name.'" created.');
    }

    public function editPlan(CloudPlan $plan): View
    {
        return view('admin.cloud.plan-form', ['plan' => $plan]);
    }

    public function updatePlan(Request $request, CloudPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->fill($this->validatedPlan($request, $plan))->save();

        $audit->log('admin.cloud_plan_updated', $request->user(), $plan, [
            'name' => $plan->name,
            'gigabytes' => $plan->gigabytes,
            'price_monthly' => $plan->price_monthly,
        ]);

        return redirect()
            ->route('admin.cloud.plans')
            ->with('status', 'Storage pack "'.$plan->name.'" updated.');
    }

    public function togglePlan(Request $request, CloudPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->forceFill(['is_active' => ! $plan->is_active])->save();

        $audit->log('admin.cloud_plan_toggled', $request->user(), $plan, [
            'is_active' => $plan->is_active,
        ]);

        return back()->with('status', 'Storage pack "'.$plan->name.'" '.($plan->is_active ? 'is on sale' : 'is paused').'.');
    }

    public function destroyPlan(Request $request, CloudPlan $plan, AuditLogger $audit): RedirectResponse
    {
        if ($plan->subscriptions()->exists()) {
            return back()->withErrors([
                'plan' => 'This pack has purchases on it and cannot be deleted. Pause it instead.',
            ]);
        }

        $audit->log('admin.cloud_plan_deleted', $request->user(), $plan, ['name' => $plan->name]);

        $plan->delete();

        return back()->with('status', 'Storage pack "'.$plan->name.'" removed.');
    }

    public function members(Request $request): View
    {
        [$key, $column, $direction] = $this->resolveSort($request, [
            'bytes' => 'metered_bytes',
            'locker' => 'locker_bytes',
            'files' => 'locker_bytes',
            'quota' => 'quota_bytes',
            'counted' => 'counted_at',
        ], 'bytes');

        $query = CloudUsage::query()->with('user');

        if (trim((string) $request->query('q')) !== '') {
            $term = trim((string) $request->query('q'));
            $query->whereHas('user', fn (Builder $query) => $query->matchingSearch($term));
        }

        if ($request->query('over') === '1') {
            $query->whereNotNull('over_since');
        }

        $usage = $query->orderBy($column, $direction)->orderBy('id', 'desc')->paginate(30)->withQueryString();
        $allowances = $this->allowanceByUser($usage->pluck('user_id')->all());
        $fileCounts = CloudFile::query()
            ->whereIn('user_id', $usage->pluck('user_id')->all() ?: [0])
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as file_count')
            ->pluck('file_count', 'user_id');

        return view('admin.cloud.members', [
            'members' => $usage,
            'allowances' => $allowances,
            'fileCounts' => $fileCounts,
            'sort' => [$key, $column, $direction],
            'freeGb' => (int) config('atutu.cloud.free_gb', 1),
            'policy' => (string) config('atutu.cloud.over_quota.policy', CloudQuotaService::POLICY_GRACE),
        ]);
    }

    public function exportMembers(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = CloudUsage::query()->with('user')->orderByDesc('metered_bytes')->get();
        $allowances = $this->allowanceByUser($rows->pluck('user_id')->all());

        $audit->log('admin.cloud_members_exported', $request->user(), null, [
            'rows' => $rows->count(),
        ]);

        return $this->csvDownload(
            'cloud-members-'.now()->format('Y-m-d').'.csv',
            ['Member', 'Files', 'Locker bytes', 'Metered bytes', 'Allowance bytes', 'Over since', 'Counted at'],
            $rows->map(function (CloudUsage $usage) use ($allowances): array {
                $allowance = $allowances[(int) $usage->user_id]['bytes'] ?? 0;

                return [
                    $usage->user?->displayName() ?? '#'.$usage->user_id,
                    (int) CloudFile::query()->where('user_id', $usage->user_id)
                        ->whereIn('status', CloudFile::COUNTED_STATUSES)->count(),
                    (int) $usage->locker_bytes,
                    (int) $usage->metered_bytes,
                    $allowance,
                    $usage->over_since?->toDateString(),
                    $usage->counted_at?->toDateTimeString(),
                ];
            }),
        );
    }

    public function windows(Request $request): View
    {
        $query = CloudSubscription::query()->with(['user', 'plan']);

        $status = (string) $request->query('status', '');

        if ($status === 'current') {
            $query->current();
        } elseif (in_array($status, [CloudSubscription::STATUS_CANCELLED, CloudSubscription::STATUS_EXPIRED], true)) {
            $query->where('status', $status);
        } elseif ($status === 'due') {
            $query->dueForRenewal();
        } elseif ($status === 'failing') {
            $query->where('renewal_failures', '>', 0);
        } elseif ($status === 'comped') {
            $query->where('is_comped', true);
        } elseif ($status === 'refunded') {
            $query->whereNotNull('refunded_at');
        }

        return view('admin.cloud.subscriptions', [
            'subscriptions' => $query->orderByDesc('id')->paginate(30)->withQueryString(),
            'status' => $status,
            'counts' => [
                'current' => (int) CloudSubscription::query()->current()->count(),
                'due' => (int) CloudSubscription::query()->dueForRenewal()->count(),
                'failing' => (int) CloudSubscription::query()->where('renewal_failures', '>', 0)->count(),
                'expired' => (int) CloudSubscription::query()->where('status', CloudSubscription::STATUS_EXPIRED)->count(),
            ],
        ]);
    }

    public function revenue(Request $request): View
    {
        $paid = CloudSubscription::query()->paid();

        $revenueTotal = (int) (clone $paid)->sum('price_paid');

        $byPlan = CloudSubscription::query()->paid()
            ->leftJoin('cloud_plans', 'cloud_plans.id', '=', 'cloud_subscriptions.cloud_plan_id')
            ->groupBy('cloud_plans.name')
            ->selectRaw('COALESCE(cloud_plans.name, ?) as name, COUNT(*) as total, COALESCE(SUM(cloud_subscriptions.price_paid),0) as revenue', ['Per-gigabyte purchase'])
            ->orderByDesc('revenue')
            ->get();

        return view('admin.cloud.revenue', [
            'stats' => [
                'revenue' => $revenueTotal,
                'purchases' => (int) (clone $paid)->count(),
                'avg' => $revenueTotal > 0 ? (int) round($revenueTotal / max(1, (int) (clone $paid)->count())) : 0,
                'gb' => (int) CloudSubscription::query()->paid()->sum('gigabytes'),
            ],
            'byPlan' => $byPlan,
            'series' => $this->dailySeries($request, 'cloud_subscriptions', 'created_at', 'COALESCE(SUM(price_paid),0)', 30),
            'currency' => (string) config('atutu.cloud.currency', 'ATT'),
            'revenueTotal' => $revenueTotal,
        ]);
    }

    public function settings(CloudQuotaService $quota): View
    {
        return view('admin.cloud.settings', [
            'quota' => $quota,
            'config' => [
                'enabled' => (bool) config('atutu.cloud.enabled', true),
                'disk' => (string) config('atutu.cloud.disk', 'local'),
                'prefix' => (string) config('atutu.cloud.prefix', 'cloud'),
                'free_gb' => (int) config('atutu.cloud.free_gb', 1),
                'rate' => (int) config('atutu.cloud.price_per_gb_monthly', 6000),
                'yearly_discount_pct' => (int) config('atutu.cloud.yearly_discount_pct', 0),
                'min_gb' => (int) config('atutu.cloud.min_gb', 1),
                'max_gb' => (int) config('atutu.cloud.max_gb', 100),
                'policy' => $quota->policy(),
                'grace_days' => (int) config('atutu.cloud.over_quota.grace_days', 30),
                'trim_order' => (string) config('atutu.cloud.over_quota.trim_order', 'oldest'),
                'protect_favorites' => (bool) config('atutu.cloud.over_quota.protect_favorites', true),
                'trash_days' => (int) config('atutu.cloud.trash_days', 30),
                'meter' => (array) config('atutu.cloud.meter', []),
                'billing' => (array) config('atutu.cloud.billing', []),
                'max_file_bytes' => (int) config('atutu.cloud.max_file_bytes', 0),
                'max_files' => (int) config('atutu.cloud.max_files', 0),
                'url_minutes' => (int) config('atutu.cloud.url_minutes', 20),
            ],
        ]);
    }

    public function grant(Request $request, CloudQuotaService $quota, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'gigabytes' => ['required', 'integer', 'min:1', 'max:1024'],
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
        ]);

        $member = User::query()->findOrFail($validated['user_id']);

        $subscription = $quota->grant($member, (int) $validated['gigabytes'], (int) $validated['days'], $request->user());

        $audit->log('admin.cloud_granted', $request->user(), $subscription, [
            'user_id' => $member->id,
            'gigabytes' => $subscription->gigabytes,
            'days' => $subscription->period_days,
        ]);

        return back()->with('status', 'Granted '.$subscription->gigabytes.' GB to '.$member->displayName().' for '.$subscription->period_days.' days.');
    }

    public function extend(Request $request, CloudSubscription $subscription, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:3650'],
        ]);

        $days = (int) $validated['days'];
        $base = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
            ? $subscription->ends_at->copy()
            : now();

        // An admin extension is not a sale, so the window is marked comped: the renewal
        // pass will not bill the member for time they were given.
        $subscription->forceFill([
            'status' => CloudSubscription::STATUS_ACTIVE,
            'starts_at' => $subscription->starts_at ?? now(),
            'ends_at' => $base->addDays($days),
            'grace_ends_at' => null,
            'auto_renew' => false,
            'is_comped' => true,
            'renewal_failures' => 0,
            'expiry_reminder_stage' => 0,
            'granted_by_id' => $request->user()->id,
        ])->save();

        $audit->log('admin.cloud_subscription_extended', $request->user(), $subscription, [
            'user_id' => $subscription->user_id,
            'days' => $days,
            'ends_at' => (string) $subscription->ends_at,
        ]);

        return back()->with('status', 'Extended '.$subscription->gigabytes.' GB until '.$subscription->ends_at->toFormattedDateString().'.');
    }

    public function cancel(Request $request, CloudSubscription $subscription, CloudQuotaService $quota, AuditLogger $audit): RedirectResponse
    {
        $owner = $subscription->user ?? User::query()->findOrFail($subscription->user_id);
        $quota->cancel($owner, $subscription);

        $audit->log('admin.cloud_subscription_cancelled', $request->user(), $subscription, [
            'user_id' => $subscription->user_id,
        ]);

        return back()->with('status', 'Auto-renewal turned off for this purchase.');
    }

    public function refund(Request $request, CloudSubscription $subscription, CloudQuotaService $quota, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if ($subscription->isRefunded()) {
            return back()->withErrors(['cloud_subscription' => 'This purchase has already been refunded.']);
        }

        $quota->refund($subscription, $request->user(), $validated['reason'] ?? null);

        $audit->log('admin.cloud_subscription_refunded', $request->user(), $subscription, [
            'user_id' => $subscription->user_id,
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', 'Refunded the unused part of this purchase.');
    }

    public function forceExpire(Request $request, CloudSubscription $subscription, AuditLogger $audit): RedirectResponse
    {
        $subscription->forceFill([
            'status' => CloudSubscription::STATUS_EXPIRED,
            'auto_renew' => false,
            'ends_at' => now(),
            'grace_ends_at' => null,
            'cancelled_at' => $subscription->cancelled_at ?? now(),
        ])->save();

        $audit->log('admin.cloud_subscription_expired', $request->user(), $subscription, [
            'user_id' => $subscription->user_id,
        ]);

        return back()->with('status', 'Window closed. The member\'s own policy now decides what happens to the bytes.');
    }

    public function toggleAutoRenew(Request $request, CloudSubscription $subscription, CloudQuotaService $quota, AuditLogger $audit): RedirectResponse
    {
        $owner = $subscription->user ?? User::query()->findOrFail($subscription->user_id);
        $updated = $quota->setAutoRenew($owner, $subscription, ! $subscription->auto_renew);

        $audit->log('admin.cloud_auto_renew_toggled', $request->user(), $updated, [
            'user_id' => $updated->user_id,
            'auto_renew' => $updated->auto_renew,
        ]);

        return back()->with('status', 'Auto-renew '.($updated->auto_renew ? 'on' : 'off').'.');
    }

    public function enforce(Request $request, CloudQuotaService $quota, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $member = User::query()->findOrFail($validated['user_id']);
        $result = $quota->applyPolicy($member);

        $audit->log('admin.cloud_policy_applied', $request->user(), $member, $result);

        return back()->with('status', $result['over']
            ? $member->displayName().' is over allowance: '.$result['locked'].' locked, '.$result['purged'].' purged, '.number_format($result['freed']).' bytes freed.'
            : $member->displayName().' is within allowance: '.$result['unlocked'].' files unlocked.');
    }

    /**
     * @param  Collection<int, CloudSubscription>  $subscriptions
     */
    private function monthlyRecurringValue(Collection $subscriptions): int
    {
        $mrr = 0;

        foreach ($subscriptions as $subscription) {
            if ((int) $subscription->price_paid <= 0) {
                continue;
            }

            $days = max(1, (int) $subscription->period_days);
            $mrr += (int) round((int) $subscription->price_paid / $days * 30);
        }

        return $mrr;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topConsumers(): array
    {
        $rows = CloudUsage::query()->with('user')->orderByDesc('metered_bytes')->limit(10)->get();
        $allowances = $this->allowanceByUser($rows->pluck('user_id')->all());

        return $rows->map(function (CloudUsage $usage) use ($allowances): array {
            $allowance = $allowances[(int) $usage->user_id]['bytes'] ?? 0;
            $used = (int) $usage->metered_bytes;

            return [
                'user_id' => (int) $usage->user_id,
                'user' => $usage->user,
                'bytes' => $used,
                'allowance' => $allowance,
                'percent' => $allowance > 0 ? min(100, (int) round($used / $allowance * 100)) : ($used > 0 ? 100 : 0),
                'over_since' => $usage->over_since,
            ];
        })->all();
    }

    /**
     * The allowance as it stands right now, not as the last reading stamped it: free
     * tier plus the gigabytes of every window still in period.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{gb: int, bytes: int}>
     */
    private function allowanceByUser(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($userIds === []) {
            return [];
        }

        $purchased = CloudSubscription::query()
            ->current()
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'gigabytes'])
            ->groupBy('user_id')
            ->map(fn (Collection $group): int => (int) $group->sum('gigabytes'));

        $free = (int) config('atutu.cloud.free_gb', 1);

        $out = [];

        foreach ($userIds as $id) {
            $gb = $free + (int) ($purchased[$id] ?? 0);
            $out[$id] = ['gb' => $gb, 'bytes' => $gb * CloudQuotaService::GB];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPlan(Request $request, ?CloudPlan $plan = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:60', Rule::unique('cloud_plans', 'slug')->ignore($plan?->id)],
            'description' => ['nullable', 'string', 'max:300'],
            'gigabytes' => ['required', 'integer', 'min:1', 'max:1024'],
            'price_monthly' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'price_yearly' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'currency' => ['required', 'string', 'size:3'],
            'badge' => ['nullable', 'string', 'max:40'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
            'is_public' => ['nullable', 'boolean'],
        ]);

        $slug = Str::slug((string) ($validated['slug'] ?? '')) ?: Str::slug($validated['name']);

        return [
            'name' => $validated['name'],
            'slug' => $this->uniqueSlug($slug, $plan),
            'description' => $validated['description'] ?? null,
            'gigabytes' => (int) $validated['gigabytes'],
            'price_monthly' => (int) $validated['price_monthly'],
            'price_yearly' => isset($validated['price_yearly']) ? (int) $validated['price_yearly'] : null,
            'currency' => strtoupper($validated['currency']),
            'badge' => $validated['badge'] ?? null,
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
            'is_public' => $request->boolean('is_public', true),
        ];
    }

    private function uniqueSlug(string $slug, ?CloudPlan $plan): string
    {
        $candidate = $slug;
        $n = 2;

        while (CloudPlan::query()
            ->where('slug', $candidate)
            ->when($plan !== null, fn (Builder $query) => $query->where('id', '!=', $plan->id))
            ->exists()
        ) {
            $candidate = $slug.'-'.$n++;
        }

        return $candidate;
    }
}
