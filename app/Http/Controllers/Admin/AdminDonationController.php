<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Donations\Models\DonationCampaignUpdate;
use App\Modules\Donations\Models\DonationRecurringPlan;
use App\Modules\Donations\Services\DonationRecurringService;
use App\Modules\Donations\Services\DonationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDonationController extends Controller
{
    use InteractsWithAdminPanel;

    private const STATES = [
        DonationCampaign::STATE_ACTIVE,
        DonationCampaign::STATE_PAUSED,
        DonationCampaign::STATE_CLOSED,
        DonationCampaign::STATE_ENDED,
    ];

    private const SORTS = ['newest', 'ending', 'raised', 'progress'];

    public function index(Request $request): View
    {
        $completed = Donation::query()->where('status', Donation::STATUS_COMPLETED);
        $raised = (int) (clone $completed)->sum('amount');
        $donationsCount = (clone $completed)->count();

        $stats = [
            'raised' => $raised,
            'donations' => $donationsCount,
            'average' => $donationsCount > 0 ? (int) round($raised / $donationsCount) : 0,
            'donors' => (clone $completed)->distinct()->count('user_id'),
            'refunded_amount' => (int) Donation::query()
                ->where('status', Donation::STATUS_REFUNDED)
                ->sum('amount'),
            'refunded_count' => Donation::query()
                ->where('status', Donation::STATUS_REFUNDED)
                ->count(),
            'campaigns' => DonationCampaign::query()->count(),
            'active_campaigns' => DonationCampaign::query()->visible()->count(),
            'paused_campaigns' => DonationCampaign::query()->whereNotNull('paused_at')->count(),
            'goal_reached' => DonationCampaign::query()->whereNotNull('goal_reached_at')->count(),
            'recurring_active' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                ->count(),
            'recurring_paused' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_PAUSED)
                ->count(),
        ];

        $series = $this->dailySeries(
            $request,
            'donations',
            'created_at',
            'SUM(amount)',
            14,
            fn ($query) => $query->where('status', Donation::STATUS_COMPLETED),
        );

        $topCampaigns = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ], 'amount')
            ->orderByDesc('donations_sum_amount')
            ->limit(6)
            ->get()
            ->map(fn (DonationCampaign $campaign) => [
                'label' => $campaign->title,
                'value' => (int) $campaign->donations_sum_amount,
            ]);

        $recentDonations = Donation::query()
            ->with(['campaign', 'user'])
            ->latest('id')
            ->limit(10)
            ->get();

        $recurringPlans = DonationRecurringPlan::query()
            ->with(['user', 'campaign'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('admin.donations.index', compact(
            'stats',
            'series',
            'topCampaigns',
            'recentDonations',
            'recurringPlans',
        ));
    }

    public function campaigns(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($state, ['all', ...self::STATES], true)) {
            $state = 'all';
        }

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'newest';
        }

        $campaigns = $this->campaignQuery($request, $search, $state, $sort)
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => DonationCampaign::query()->count(),
            'active' => DonationCampaign::query()->visible()->count(),
            'paused' => DonationCampaign::query()->whereNotNull('paused_at')->count(),
            'goal_reached' => DonationCampaign::query()->whereNotNull('goal_reached_at')->count(),
            'featured' => DonationCampaign::query()->where('is_featured', true)->count(),
            'raised' => (int) Donation::query()
                ->where('status', Donation::STATUS_COMPLETED)
                ->sum('amount'),
        ];

        return view('admin.donations.campaigns', compact(
            'campaigns',
            'search',
            'state',
            'sort',
            'stats',
        ));
    }

    public function records(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $campaignId = (int) $request->query('campaign_id', 0);

        if (! in_array($status, ['all', ...Donation::STATUSES], true)) {
            $status = 'all';
        }

        $donations = Donation::query()
            ->with(['campaign', 'user', 'refundedBy'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($campaignId > 0, fn (Builder $query) => $query->where('donation_campaign_id', $campaignId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('reference', 'like', $term)
                        ->orWhereHas('user', fn (Builder $query) => $query
                            ->where('name', 'like', $term)
                            ->orWhere('phone', 'like', $term));
                });
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $completed = Donation::query()->where('status', Donation::STATUS_COMPLETED);
        $completedCount = (clone $completed)->count();
        $raised = (int) (clone $completed)->sum('amount');

        $stats = [
            'total' => Donation::query()->count(),
            'raised' => $raised,
            'average' => $completedCount > 0 ? (int) round($raised / $completedCount) : 0,
            'refunded' => (int) Donation::query()
                ->where('status', Donation::STATUS_REFUNDED)
                ->sum('amount'),
            'refunded_count' => Donation::query()
                ->where('status', Donation::STATUS_REFUNDED)
                ->count(),
        ];

        $campaignOptions = DonationCampaign::query()
            ->orderBy('title')
            ->get(['id', 'title']);

        return view('admin.donations.records', compact(
            'donations',
            'campaignOptions',
            'stats',
            'search',
            'status',
            'campaignId',
        ));
    }

    public function recurring(Request $request): View
    {
        $status = (string) $request->query('status', 'all');
        $campaignId = (int) $request->query('campaign_id', 0);

        if (! in_array($status, ['all', ...DonationRecurringPlan::STATUSES], true)) {
            $status = 'all';
        }

        $plans = DonationRecurringPlan::query()
            ->with(['user', 'campaign'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($campaignId > 0, fn (Builder $query) => $query->where('donation_campaign_id', $campaignId))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => DonationRecurringPlan::query()->count(),
            'active' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                ->count(),
            'paused' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_PAUSED)
                ->count(),
            'cancelled' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_CANCELLED)
                ->count(),
            'pledged' => (int) DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                ->sum('amount'),
        ];

        $campaignOptions = DonationCampaign::query()
            ->orderBy('title')
            ->get(['id', 'title']);

        return view('admin.donations.recurring', compact(
            'plans',
            'campaignOptions',
            'stats',
            'status',
            'campaignId',
        ));
    }

    public function donors(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $donors = Donation::query()
            ->with('user')
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereNotNull('user_id')
            ->selectRaw('user_id, COUNT(*) as donations_count, SUM(amount) as total_amount, MIN(created_at) as first_donation_at, MAX(created_at) as last_donation_at')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->whereHas('user', fn (Builder $query) => $query
                    ->where('name', 'like', $term)
                    ->orWhere('phone', 'like', $term));
            })
            ->groupBy('user_id')
            ->orderByDesc('total_amount')
            ->paginate(100)
            ->withQueryString();

        $raised = (int) Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereNotNull('user_id')
            ->sum('amount');

        $donorCount = (int) Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereNotNull('user_id')
            ->distinct()
            ->count('user_id');

        $repeatDonors = (int) Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereNotNull('user_id')
            ->selectRaw('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        $stats = [
            'donors' => $donorCount,
            'repeat' => $repeatDonors,
            'raised' => $raised,
            'average' => $donorCount > 0 ? (int) round($raised / $donorCount) : 0,
        ];

        return view('admin.donations.donors', compact('donors', 'stats', 'search'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? Carbon::now()->subDays(29)->startOfDay();
        $to = $to ?? Carbon::now()->endOfDay();

        if ($from->diffInDays($to) > 60) {
            $from = $to->copy()->subDays(60)->startOfDay();
        }

        $completed = Donation::query()
            ->where('status', Donation::STATUS_COMPLETED)
            ->whereBetween('created_at', [$from, $to]);

        $raised = (int) (clone $completed)->sum('amount');
        $donationsCount = (clone $completed)->count();

        $refunded = Donation::query()
            ->where('status', Donation::STATUS_REFUNDED)
            ->whereBetween('created_at', [$from, $to]);

        $stats = [
            'raised' => $raised,
            'donations' => $donationsCount,
            'donors' => (clone $completed)->distinct()->count('user_id'),
            'average' => $donationsCount > 0 ? (int) round($raised / $donationsCount) : 0,
            'refunded' => (int) (clone $refunded)->sum('amount'),
            'refunded_count' => (clone $refunded)->count(),
            'recurring_active' => DonationRecurringPlan::query()
                ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                ->count(),
        ];

        $amountSeries = $this->dailySeries(
            $request,
            'donations',
            'created_at',
            'SUM(amount)',
            30,
            fn ($query) => $query->where('status', Donation::STATUS_COMPLETED),
        );

        $donationSeries = $this->dailySeries(
            $request,
            'donations',
            'created_at',
            'COUNT(*)',
            30,
            fn ($query) => $query->where('status', Donation::STATUS_COMPLETED),
        );

        $topCampaigns = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED)
                    ->whereBetween('created_at', [$from, $to]),
            ], 'amount')
            ->orderByDesc('donations_sum_amount')
            ->limit(6)
            ->get()
            ->map(fn (DonationCampaign $campaign) => [
                'label' => $campaign->title,
                'value' => (int) $campaign->donations_sum_amount,
            ]);

        $categoryTotals = Donation::query()
            ->join('donation_campaigns', 'donation_campaigns.id', '=', 'donations.donation_campaign_id')
            ->where('donations.status', Donation::STATUS_COMPLETED)
            ->whereBetween('donations.created_at', [$from, $to])
            ->selectRaw('donation_campaigns.category as category, SUM(donations.amount) as total')
            ->groupBy('donation_campaigns.category')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'label' => Str::headline((string) $row->category),
                'value' => (int) $row->total,
            ]);

        return view('admin.donations.reports', compact(
            'from',
            'to',
            'stats',
            'amountSeries',
            'donationSeries',
            'topCampaigns',
            'categoryTotals',
        ));
    }

    public function show(Request $request, DonationCampaign $campaign): View
    {
        $campaign = $this->campaignQuery($request, '', 'all', 'newest')
            ->whereKey($campaign->id)
            ->firstOrFail();

        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...Donation::STATUSES], true)) {
            $status = 'all';
        }

        $donations = $campaign->donations()
            ->with('user')
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('reference', 'like', $term)
                        ->orWhereHas('user', fn (Builder $query) => $query
                            ->where('name', 'like', $term)
                            ->orWhere('phone', 'like', $term));
                });
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $updates = $campaign->updates()
            ->with('author')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        $plans = $campaign->recurringPlans()
            ->with('user')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $raised = (int) $campaign->donations_sum_amount;
        $goal = (int) $campaign->goal_amount;

        $stats = [
            'raised' => $raised,
            'goal' => $goal,
            'remaining' => max(0, $goal - $raised),
            'percent' => $goal > 0 ? min(100, (int) round($raised / $goal * 100)) : 0,
            'donations' => (int) $campaign->donations_count,
            'donors' => (int) $campaign->donations()
                ->where('status', Donation::STATUS_COMPLETED)
                ->distinct()
                ->count('user_id'),
            'average' => (int) $campaign->donations_count > 0
                ? (int) round($raised / (int) $campaign->donations_count)
                : 0,
            'refunded' => (int) $campaign->donations()
                ->where('status', Donation::STATUS_REFUNDED)
                ->sum('amount'),
            'updates' => (int) $campaign->updates_count,
            'recurring_active' => $plans
                ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                ->count(),
            'recurring_paused' => $plans
                ->where('status', DonationRecurringPlan::STATUS_PAUSED)
                ->count(),
        ];

        return view('admin.donations.show', compact(
            'campaign',
            'donations',
            'updates',
            'plans',
            'search',
            'status',
            'stats',
        ));
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateCampaign($request, true);

        $campaign = DonationCampaign::query()->create([
            ...$this->campaignAttributes($validated),
            'slug' => $this->uniqueSlug($validated['slug'] ?? null, (string) $validated['title']),
            'created_by' => $request->user()->id,
        ]);

        $audit->log('admin.donation_campaign_created', $request->user(), $campaign, [
            'title' => $campaign->title,
            'goal_amount' => $campaign->goal_amount,
        ]);

        return redirect()
            ->route('admin.donations.show', $campaign)
            ->with('status', 'Created "'.$campaign->title.'".');
    }

    public function update(
        Request $request,
        DonationCampaign $campaign,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $this->validateCampaign($request, false, $campaign);

        $attributes = $this->campaignAttributes($validated);

        if (array_key_exists('slug', $validated) && trim((string) $validated['slug']) !== '') {
            $attributes['slug'] = $this->uniqueSlug(
                $validated['slug'],
                (string) ($validated['title'] ?? $campaign->title),
                $campaign->id,
            );
        }

        $campaign->fill($attributes)->save();

        $audit->log('admin.donation_campaign_updated', $request->user(), $campaign, [
            'fields' => array_keys($attributes),
        ]);

        return back()->with('status', 'Saved "'.$campaign->title.'".');
    }

    public function status(
        Request $request,
        DonationCampaign $campaign,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'close', 'reopen', 'feature', 'unfeature'])],
        ]);

        $now = now();

        switch ($validated['action']) {
            case 'pause':
                $campaign->forceFill(['paused_at' => $now])->save();
                break;
            case 'resume':
                $campaign->forceFill(['paused_at' => null])->save();
                break;
            case 'close':
                $campaign->forceFill([
                    'closed_at' => $now,
                    'is_active' => false,
                ])->save();

                DonationRecurringPlan::query()
                    ->where('donation_campaign_id', $campaign->id)
                    ->where('status', DonationRecurringPlan::STATUS_ACTIVE)
                    ->update([
                        'status' => DonationRecurringPlan::STATUS_PAUSED,
                        'paused_at' => $now,
                    ]);
                break;
            case 'reopen':
                $campaign->forceFill([
                    'closed_at' => null,
                    'paused_at' => null,
                    'is_active' => true,
                ])->save();
                break;
            case 'feature':
                $campaign->forceFill(['is_featured' => true])->save();
                break;
            case 'unfeature':
                $campaign->forceFill(['is_featured' => false])->save();
                break;
        }

        $audit->log('admin.donation_campaign_'.$validated['action'], $request->user(), $campaign, [
            'state' => $campaign->fresh()->state(),
        ]);

        $message = match ($validated['action']) {
            'pause' => 'Paused "'.$campaign->title.'".',
            'resume' => 'Resumed "'.$campaign->title.'".',
            'close' => 'Closed "'.$campaign->title.'" and paused its recurring donations.',
            'reopen' => 'Reopened "'.$campaign->title.'".',
            'feature' => 'Featured "'.$campaign->title.'".',
            default => 'Removed "'.$campaign->title.'" from featured.',
        };

        return back()->with('status', $message);
    }

    public function storeUpdate(
        Request $request,
        DonationCampaign $campaign,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'url', 'max:500'],
        ]);

        $update = $campaign->updates()->create([
            'created_by' => $request->user()->id,
            'title' => $validated['title'],
            'body' => $validated['body'] ?? null,
            'image_url' => $validated['image_url'] ?? null,
            'published_at' => now(),
            'donation_campaign_id' => $campaign->id,
        ]);

        $audit->log('admin.donation_update_created', $request->user(), $update, [
            'campaign_id' => $campaign->id,
        ]);

        return back()->with('status', 'Published a campaign update.');
    }

    public function destroyUpdate(
        Request $request,
        DonationCampaignUpdate $update,
        AuditLogger $audit,
    ): RedirectResponse {
        $audit->log('admin.donation_update_deleted', $request->user(), $update, [
            'campaign_id' => $update->donation_campaign_id,
        ]);

        $update->delete();

        return back()->with('status', 'Deleted the campaign update.');
    }

    public function refund(
        Request $request,
        Donation $donation,
        DonationService $donations,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $refunded = $donations->refund(
                $donation,
                $request->user(),
                $validated['reason'] ?? null,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.donation_refunded', $request->user(), $refunded, [
            'amount' => $refunded->amount,
            'reference' => $refunded->reference,
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with(
            'status',
            'Refunded '.Money::format((int) $refunded->amount, $refunded->currency).' ('.$refunded->reference.').',
        );
    }

    public function recurringStatus(
        Request $request,
        DonationRecurringPlan $plan,
        DonationRecurringService $recurring,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'cancel'])],
        ]);

        try {
            match ($validated['action']) {
                'pause' => $recurring->pause($plan),
                'resume' => $recurring->resume($plan),
                default => $recurring->cancel($plan),
            };
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.donation_recurring_'.$validated['action'], $request->user(), $plan, [
            'user_id' => $plan->user_id,
            'campaign_id' => $plan->donation_campaign_id,
        ]);

        return back()->with('status', 'Recurring donation '.$validated['action'].'d.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $request->validate([
            'campaign_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(Donation::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $rows = Donation::query()
            ->with(['campaign', 'user'])
            ->when(isset($filters['campaign_id']), fn (Builder $query) => $query
                ->where('donation_campaign_id', (int) $filters['campaign_id']))
            ->when(isset($filters['status']), fn (Builder $query) => $query
                ->where('status', $filters['status']))
            ->when(isset($filters['q']) && trim((string) $filters['q']) !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('reference', 'like', $term)
                        ->orWhereHas('user', fn (Builder $query) => $query
                            ->where('name', 'like', $term)
                            ->orWhere('phone', 'like', $term));
                });
            })
            ->latest('id')
            ->cursor()
            ->map(fn (Donation $donation) => [
                $donation->id,
                $donation->reference,
                $donation->donation_campaign_id,
                $donation->campaign?->title,
                $donation->user_id,
                $donation->user?->displayName(),
                $donation->user?->phone,
                $donation->amount,
                $donation->currency,
                $donation->status,
                $donation->anonymous ? 'yes' : 'no',
                $donation->recurring_plan_id,
                optional($donation->refunded_at)->toDateTimeString(),
                $donation->refund_reason,
                optional($donation->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.donations_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-donations-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Receipt',
                'Campaign ID',
                'Campaign',
                'Donor ID',
                'Donor',
                'Phone',
                'Amount',
                'Currency',
                'Status',
                'Anonymous',
                'Recurring plan',
                'Refunded at',
                'Refund reason',
                'Created',
            ],
            $rows,
        );
    }

    public function campaignsExport(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($state, ['all', ...self::STATES], true)) {
            $state = 'all';
        }

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'newest';
        }

        $rows = $this->campaignQuery($request, $search, $state, $sort)
            ->latest('id')
            ->cursor()
            ->map(fn (DonationCampaign $campaign) => [
                $campaign->id,
                $campaign->title,
                $campaign->slug,
                $campaign->organization,
                $campaign->category,
                $campaign->state(),
                $campaign->goal_amount,
                (int) $campaign->donations_sum_amount,
                (int) $campaign->donations_count,
                $campaign->is_featured ? 'yes' : 'no',
                optional($campaign->ends_at)->toDateTimeString(),
                optional($campaign->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.donation_campaigns_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
            'sort' => $sort,
        ]);

        return $this->csvDownload(
            'atutu-donation-campaigns-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Title',
                'Slug',
                'Organization',
                'Category',
                'State',
                'Goal',
                'Raised',
                'Donations',
                'Featured',
                'Ends',
                'Created',
            ],
            $rows,
        );
    }

    private function campaignQuery(
        Request $request,
        string $search,
        string $state,
        string $sort,
    ): Builder {
        $query = DonationCampaign::query()
            ->withSum([
                'donations as donations_sum_amount' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ], 'amount')
            ->withCount([
                'donations as donations_count' => fn (Builder $query) => $query
                    ->where('status', Donation::STATUS_COMPLETED),
            ])
            ->withCount('updates');

        if ($search !== '') {
            $term = '%'.addcslashes($search, '%_\\').'%';

            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('organization', 'like', $term)
                    ->orWhere('slug', 'like', $term);
            });
        }

        match ($state) {
            DonationCampaign::STATE_ACTIVE => $query->visible(),
            DonationCampaign::STATE_PAUSED => $query->whereNotNull('paused_at'),
            DonationCampaign::STATE_CLOSED => $query->where(fn (Builder $query) => $query
                ->whereNotNull('closed_at')
                ->orWhere('is_active', false)),
            DonationCampaign::STATE_ENDED => $query->whereNotNull('ends_at')
                ->where('ends_at', '<', now()),
            default => null,
        };

        match ($sort) {
            'ending' => $query->orderByRaw('ends_at IS NULL')->orderBy('ends_at')->orderByDesc('id'),
            'raised' => $query->orderByDesc('donations_sum_amount')->orderByDesc('id'),
            'progress' => $query->orderByRaw('CASE WHEN goal_amount > 0 THEN (donations_sum_amount * 1.0 / goal_amount) ELSE 0 END DESC')
                ->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCampaign(Request $request, bool $creating, ?DonationCampaign $campaign = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:180', Rule::unique('donation_campaigns', 'slug')->ignore($campaign?->id)],
            'organization' => [$required, 'string', 'max:160'],
            'category' => ['nullable', Rule::in(DonationCampaign::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'goal_amount' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'ends_at' => ['nullable', 'date'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function campaignAttributes(array $validated): array
    {
        $attributes = [];

        foreach ([
            'title',
            'organization',
            'category',
            'description',
            'image_url',
            'goal_amount',
            'currency',
            'ends_at',
            'is_featured',
            'is_active',
            'position',
        ] as $key) {
            if (! array_key_exists($key, $validated)) {
                continue;
            }

            if ($validated[$key] === null && in_array($key, [
                'category',
                'goal_amount',
                'currency',
                'is_featured',
                'is_active',
                'position',
            ], true)) {
                continue;
            }

            $attributes[$key] = $validated[$key];
        }

        if (array_key_exists('currency', $attributes) && $attributes['currency'] !== null) {
            $attributes['currency'] = strtoupper((string) $attributes['currency']);
        }

        return $attributes;
    }

    private function uniqueSlug(?string $slug, string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug !== null && trim($slug) !== '' ? $slug : $title);

        if ($base === '') {
            $base = 'campaign';
        }

        $candidate = $base;
        $suffix = 2;

        while (DonationCampaign::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
