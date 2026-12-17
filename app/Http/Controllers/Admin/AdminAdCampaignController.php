<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Ads\Models\AdDailyMetric;
use App\Modules\Ads\Models\AdViewer;
use App\Modules\Ads\Services\AdService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAdCampaignController extends Controller
{
    use InteractsWithAdminPanel;

    private const STATUSES = [
        AdCampaign::STATUS_PENDING,
        AdCampaign::STATUS_ACTIVE,
        AdCampaign::STATUS_PAUSED,
        AdCampaign::STATUS_COMPLETED,
        AdCampaign::STATUS_CANCELLED,
        AdCampaign::STATUS_REJECTED,
    ];

    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const SORTS = [
        'newest' => ['id', 'desc'],
        'oldest' => ['id', 'asc'],
        'spend' => ['spent', 'desc'],
        'budget' => ['budget', 'desc'],
        'impressions' => ['impressions_count', 'desc'],
        'clicks' => ['clicks_count', 'desc'],
    ];

    public function index(Request $request): View
    {
        $counts = $this->statusCounts();

        $totals = AdCampaign::query()
            ->selectRaw('COALESCE(SUM(budget), 0) as budget')
            ->selectRaw('COALESCE(SUM(spent), 0) as spent')
            ->selectRaw('COALESCE(SUM(impressions_count), 0) as impressions')
            ->selectRaw('COALESCE(SUM(reach_count), 0) as reach')
            ->selectRaw('COALESCE(SUM(clicks_count), 0) as clicks')
            ->first();

        $impressions = (int) ($totals->impressions ?? 0);
        $clicks = (int) ($totals->clicks ?? 0);

        $stats = [
            'pending' => (int) ($counts[AdCampaign::STATUS_PENDING] ?? 0),
            'active' => (int) ($counts[AdCampaign::STATUS_ACTIVE] ?? 0),
            'paused' => (int) ($counts[AdCampaign::STATUS_PAUSED] ?? 0),
            'completed' => (int) ($counts[AdCampaign::STATUS_COMPLETED] ?? 0),
            'cancelled' => (int) ($counts[AdCampaign::STATUS_CANCELLED] ?? 0),
            'rejected' => (int) ($counts[AdCampaign::STATUS_REJECTED] ?? 0),
            'budget' => (int) ($totals->budget ?? 0),
            'spent' => (int) ($totals->spent ?? 0),
            'impressions' => $impressions,
            'reach' => (int) ($totals->reach ?? 0),
            'clicks' => $clicks,
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0,
        ];

        $series = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(impressions)', 14);
        $clicksSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(clicks)', 14);
        $spendSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(spend)', 14);

        $topAdvertisers = AdCampaign::query()
            ->selectRaw('user_id, SUM(spent) as spent_total')
            ->with('user')
            ->groupBy('user_id')
            ->orderByDesc('spent_total')
            ->take(8)
            ->get()
            ->map(fn (AdCampaign $campaign) => [
                'label' => $campaign->user?->displayName() ?? 'User #'.$campaign->user_id,
                'value' => (int) $campaign->spent_total,
            ]);

        $latestCampaigns = AdCampaign::query()
            ->with('user')
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.ads.index', compact(
            'stats',
            'series',
            'clicksSeries',
            'spendSeries',
            'topAdvertisers',
            'latestCampaigns',
        ));
    }

    public function campaigns(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $slot = (string) $request->query('slot', 'all');

        if (! in_array($state, ['all', ...self::STATUSES], true)) {
            $state = 'all';
        }

        $slots = $this->slotOptions();

        if ($slot !== 'all' && ! $slots->contains($slot)) {
            $slot = 'all';
        }

        $sorts = self::SORTS;
        $sort = (string) $request->query('sort', 'newest');

        if (! isset($sorts[$sort])) {
            $sort = 'newest';
        }

        [$sortColumn, $sortDirection] = $sorts[$sort];

        $campaigns = $this->filteredCampaigns($request, $search, $state, $slot)
            ->with('user')
            ->orderBy($sortColumn, $sortDirection)
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $counts = $this->statusCounts();

        $stats = [
            'total' => (int) $counts->sum(),
            'pending' => (int) ($counts[AdCampaign::STATUS_PENDING] ?? 0),
            'active' => (int) ($counts[AdCampaign::STATUS_ACTIVE] ?? 0),
            'impressions' => (int) AdCampaign::query()->sum('impressions_count'),
            'clicks' => (int) AdCampaign::query()->sum('clicks_count'),
            'spend' => (int) AdCampaign::query()->sum('spent'),
            'budget' => (int) AdCampaign::query()->sum('budget'),
        ];

        return view('admin.ads.campaigns', compact(
            'campaigns',
            'search',
            'state',
            'slot',
            'slots',
            'sort',
            'counts',
            'stats',
        ));
    }

    public function pending(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $campaigns = AdCampaign::query()
            ->with('user')
            ->where('status', AdCampaign::STATUS_PENDING)
            ->when($search !== '', fn (Builder $query) => $this->searchCampaigns($query, $search))
            ->oldest('id')
            ->paginate(100)
            ->withQueryString();

        $today = now()->startOfDay();

        $stats = [
            'pending' => AdCampaign::query()
                ->where('status', AdCampaign::STATUS_PENDING)
                ->count(),
            'reserved' => (int) AdCampaign::query()
                ->where('status', AdCampaign::STATUS_PENDING)
                ->sum('budget'),
            'approved_today' => AdCampaign::query()
                ->where('status', AdCampaign::STATUS_ACTIVE)
                ->where('reviewed_at', '>=', $today)
                ->count(),
            'rejected_today' => AdCampaign::query()
                ->where('status', AdCampaign::STATUS_REJECTED)
                ->where('reviewed_at', '>=', $today)
                ->count(),
        ];

        return view('admin.ads.pending', compact('campaigns', 'search', 'stats'));
    }

    public function advertisers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $sort = (string) $request->query('sort', 'spend');

        $sorts = [
            'spend' => 'spent_total',
            'budget' => 'budget_total',
            'impressions' => 'impressions_total',
            'clicks' => 'clicks_total',
            'campaigns' => 'campaigns_count',
            'newest' => 'last_campaign_at',
        ];

        if (! isset($sorts[$sort])) {
            $sort = 'spend';
        }

        $advertisers = AdCampaign::query()
            ->select('user_id')
            ->selectRaw('COUNT(*) as campaigns_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active_count', [AdCampaign::STATUS_ACTIVE])
            ->selectRaw('COALESCE(SUM(budget), 0) as budget_total')
            ->selectRaw('COALESCE(SUM(spent), 0) as spent_total')
            ->selectRaw('COALESCE(SUM(impressions_count), 0) as impressions_total')
            ->selectRaw('COALESCE(SUM(clicks_count), 0) as clicks_total')
            ->selectRaw('MAX(created_at) as last_campaign_at')
            ->with('user')
            ->groupBy('user_id')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('user', fn (Builder $user) => $user
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%'))
                        ->when(ctype_digit($search), fn (Builder $query) => $query->orWhere('user_id', (int) $search));
                });
            })
            ->orderByDesc($sorts[$sort])
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'advertisers' => (int) AdCampaign::query()->distinct()->count('user_id'),
            'active' => (int) AdCampaign::query()
                ->where('status', AdCampaign::STATUS_ACTIVE)
                ->distinct()
                ->count('user_id'),
            'spent' => (int) AdCampaign::query()->sum('spent'),
            'budget' => (int) AdCampaign::query()->sum('budget'),
        ];

        return view('admin.ads.advertisers', compact('advertisers', 'search', 'sort', 'stats'));
    }

    public function placements(AdService $ads): View
    {
        $placements = AdCampaign::query()
            ->select('slot', 'size')
            ->selectRaw('COUNT(*) as campaigns_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active_count', [AdCampaign::STATUS_ACTIVE])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [AdCampaign::STATUS_PENDING])
            ->selectRaw('COALESCE(SUM(budget), 0) as budget_total')
            ->selectRaw('COALESCE(SUM(spent), 0) as spent_total')
            ->selectRaw('COALESCE(SUM(impressions_count), 0) as impressions_total')
            ->selectRaw('COALESCE(SUM(clicks_count), 0) as clicks_total')
            ->selectRaw('COALESCE(AVG(NULLIF(cpm, 0)), 0) as cpm_average')
            ->groupBy('slot', 'size')
            ->orderByDesc('spent_total')
            ->get();

        $options = $ads->options();

        return view('admin.ads.placements', compact('placements', 'options'));
    }

    public function viewers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $clicked = (string) $request->query('clicked', 'all');

        if (! in_array($clicked, ['all', 'yes', 'no'], true)) {
            $clicked = 'all';
        }

        $viewers = AdViewer::query()
            ->with(['user', 'campaign'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('user', function (Builder $user) use ($search): void {
                        if (ctype_digit($search)) {
                            $user->where('id', (int) $search);
                        }

                        $user->orWhere('name', 'like', '%'.$search.'%');
                    })->orWhereHas('campaign', function (Builder $campaign) use ($search): void {
                        if (ctype_digit($search)) {
                            $campaign->where('id', (int) $search);
                        }

                        $campaign->orWhere('headline', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($clicked === 'yes', fn (Builder $query) => $query->whereNotNull('clicked_at'))
            ->when($clicked === 'no', fn (Builder $query) => $query->whereNull('clicked_at'))
            ->orderByDesc('first_seen_at')
            ->paginate(100)
            ->withQueryString();

        $total = AdViewer::query()->count();
        $clickedCount = AdViewer::query()->whereNotNull('clicked_at')->count();

        $stats = [
            'viewers' => $total,
            'unique' => (int) AdViewer::query()->distinct()->count('user_id'),
            'clicked' => $clickedCount,
            'rate' => $total > 0 ? round($clickedCount / $total * 100, 2) : 0.0,
        ];

        return view('admin.ads.viewers', compact('viewers', 'search', 'clicked', 'stats'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $fromDay = $from->toDateString();
        $toDay = $to->toDateString();

        $totals = AdDailyMetric::query()
            ->whereBetween('day', [$fromDay, $toDay])
            ->selectRaw('COALESCE(SUM(impressions), 0) as impressions')
            ->selectRaw('COALESCE(SUM(reach), 0) as reach')
            ->selectRaw('COALESCE(SUM(clicks), 0) as clicks')
            ->selectRaw('COALESCE(SUM(spend), 0) as spend')
            ->first();

        $impressions = (int) ($totals->impressions ?? 0);
        $clicks = (int) ($totals->clicks ?? 0);

        $stats = [
            'impressions' => $impressions,
            'reach' => (int) ($totals->reach ?? 0),
            'clicks' => $clicks,
            'spend' => (int) ($totals->spend ?? 0),
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0,
            'active' => AdCampaign::query()->where('status', AdCampaign::STATUS_ACTIVE)->count(),
        ];

        $impressionsSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(impressions)', 30);
        $clicksSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(clicks)', 30);
        $spendSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(spend)', 30);

        $spendByAdvertiser = DB::table('ad_daily_metrics as m')
            ->join('ad_campaigns as c', 'c.id', '=', 'm.ad_campaign_id')
            ->whereBetween('m.day', [$fromDay, $toDay])
            ->selectRaw('c.user_id, SUM(m.spend) as spend_total')
            ->groupBy('c.user_id')
            ->orderByDesc('spend_total')
            ->limit(8)
            ->get();

        $advertisers = User::query()
            ->whereIn('id', $spendByAdvertiser->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $topAdvertisers = $spendByAdvertiser->map(fn ($row) => [
            'label' => $advertisers[$row->user_id]?->displayName() ?? 'User #'.$row->user_id,
            'value' => (int) $row->spend_total,
        ]);

        $audienceItems = DB::table('ad_daily_metrics as m')
            ->join('ad_campaigns as c', 'c.id', '=', 'm.ad_campaign_id')
            ->whereBetween('m.day', [$fromDay, $toDay])
            ->selectRaw('c.target_audience as label, SUM(m.impressions) as total')
            ->groupByRaw('c.target_audience')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => Str::headline((string) ($row->label ?: 'everyone')),
                'value' => (int) $row->total,
            ]);

        $locationItems = DB::table('ad_daily_metrics as m')
            ->join('ad_campaigns as c', 'c.id', '=', 'm.ad_campaign_id')
            ->whereBetween('m.day', [$fromDay, $toDay])
            ->selectRaw('c.target_location as location, SUM(m.impressions) as total')
            ->groupBy('c.target_location')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => $row->location !== null && $row->location !== '' ? (string) $row->location : 'All locations',
                'value' => (int) $row->total,
            ]);

        $dailyRows = AdDailyMetric::query()
            ->whereBetween('day', [$fromDay, $toDay])
            ->selectRaw('day, SUM(impressions) as impressions, SUM(reach) as reach, SUM(clicks) as clicks, SUM(spend) as spend')
            ->groupBy('day')
            ->orderByDesc('day')
            ->get();

        return view('admin.ads.reports', compact(
            'stats',
            'impressionsSeries',
            'clicksSeries',
            'spendSeries',
            'topAdvertisers',
            'audienceItems',
            'locationItems',
            'dailyRows',
            'from',
            'to',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $slot = (string) $request->query('slot', 'all');

        if (! in_array($state, ['all', ...self::STATUSES], true)) {
            $state = 'all';
        }

        $rows = $this->filteredCampaigns($request, $search, $state, $slot)
            ->with('user')
            ->latest('id')
            ->cursor()
            ->map(fn (AdCampaign $campaign) => [
                $campaign->id,
                $campaign->user_id,
                $campaign->user?->displayName(),
                $campaign->headline,
                $campaign->slot,
                $campaign->size,
                $campaign->status,
                $campaign->budget,
                $campaign->spent,
                $campaign->impressions_count,
                $campaign->reach_count,
                $campaign->clicks_count,
                optional($campaign->starts_at)->toDateTimeString(),
                optional($campaign->ends_at)->toDateTimeString(),
                optional($campaign->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.ad_campaigns_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
            'slot' => $slot,
        ]);

        return $this->csvDownload(
            'atutu-advertise-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Advertiser ID',
                'Advertiser',
                'Headline',
                'Slot',
                'Size',
                'Status',
                'Budget',
                'Spent',
                'Impressions',
                'Reach',
                'Clicks',
                'Starts',
                'Ends',
                'Created',
            ],
            $rows,
        );
    }

    public function show(Request $request, AdCampaign $ad): View
    {
        $ad->load(['user', 'reviewer']);

        $search = trim((string) $request->query('q'));

        $viewers = AdViewer::query()
            ->with('user')
            ->where('ad_campaign_id', $ad->id)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('user', function (Builder $query) use ($search): void {
                    if (ctype_digit($search)) {
                        $query->where('id', (int) $search);
                    }

                    $query->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('first_seen_at')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'budget' => (int) $ad->budget,
            'spent' => (int) $ad->spent,
            'remaining' => $ad->remainingBudget(),
            'impressions' => (int) $ad->impressions_count,
            'reach' => (int) $ad->reach_count,
            'clicks' => (int) $ad->clicks_count,
            'ctr' => $ad->engagementRate(),
        ];

        $constrain = fn ($query) => $query->where('ad_campaign_id', $ad->id);
        $series = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(impressions)', 14, $constrain);
        $clicksSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(clicks)', 14, $constrain);
        $spendSeries = $this->dailySeries($request, 'ad_daily_metrics', 'day', 'SUM(spend)', 14, $constrain);

        return view('admin.ads.show', compact(
            'ad',
            'viewers',
            'stats',
            'search',
            'series',
            'clicksSeries',
            'spendSeries',
        ));
    }

    public function cancel(
        Request $request,
        AdCampaign $ad,
        AdService $ads,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $cancelled = $ads->cancel($ad);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.ad_cancelled', $request->user(), $cancelled, [
            'refunded' => $cancelled->remainingBudget(),
            'spent' => $cancelled->spent,
        ]);

        return back()->with(
            'status',
            'Cancelled "'.$cancelled->headline.'" and refunded '
                .number_format($cancelled->remainingBudget())
                .' '.config('atutu.wallet.currency', 'ATT').'.',
        );
    }

    public function approve(
        Request $request,
        AdCampaign $ad,
        AdService $ads,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $approved = $ads->approve($ad, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.ad_approved', $request->user(), $approved, [
            'user_id' => $approved->user_id,
        ]);

        return back()->with('status', 'Approved "'.$approved->headline.'".');
    }

    public function reject(
        Request $request,
        AdCampaign $ad,
        AdService $ads,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $rejected = $ads->reject($ad, $validated['reason'], $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.ad_rejected', $request->user(), $rejected, [
            'user_id' => $rejected->user_id,
            'reason' => $validated['reason'],
            'refunded' => $rejected->remainingBudget(),
        ]);

        return back()->with('status', 'Rejected "'.$rejected->headline.'" and refunded the budget.');
    }

    public function pause(
        Request $request,
        AdCampaign $ad,
        AdService $ads,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $paused = $ads->pause($ad);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.ad_paused', $request->user(), $paused);

        return back()->with('status', 'Paused "'.$paused->headline.'".');
    }

    public function resume(
        Request $request,
        AdCampaign $ad,
        AdService $ads,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $resumed = $ads->resume($ad);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.ad_resumed', $request->user(), $resumed);

        return back()->with('status', 'Resumed "'.$resumed->headline.'".');
    }

    private function filteredCampaigns(
        Request $request,
        string $search,
        string $state,
        string $slot,
    ): Builder {
        return AdCampaign::query()
            ->when($search !== '', fn (Builder $query) => $this->searchCampaigns($query, $search))
            ->when($state !== 'all', fn (Builder $query) => $query->where('status', $state))
            ->when($slot !== 'all', fn (Builder $query) => $query->where('slot', $slot))
            ->when(
                $request->query('from') || $request->query('to'),
                fn (Builder $query) => $this->applyDateRange($query, $request),
            );
    }

    private function searchCampaigns(Builder $query, string $search): Builder
    {
        return $query->where(function (Builder $query) use ($search): void {
            if (ctype_digit($search)) {
                $query->where('id', (int) $search);
            }

            $query->orWhere('headline', 'like', '%'.$search.'%')
                ->orWhere('tagline', 'like', '%'.$search.'%')
                ->orWhere('link_url', 'like', '%'.$search.'%')
                ->orWhereHas('user', function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%');
                });
        });
    }

    private function statusCounts()
    {
        return AdCampaign::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
    }

    private function slotOptions()
    {
        return AdCampaign::query()
            ->select('slot')
            ->distinct()
            ->orderBy('slot')
            ->pluck('slot')
            ->filter()
            ->values();
    }
}
