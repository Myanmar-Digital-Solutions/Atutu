<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamEarning;
use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Jobs\Models\JobTeamReview;
use App\Modules\Jobs\Services\JobTeamService;
use App\Modules\Jobs\Services\TeamEconomyService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin console for crews: discovery, verification, suspension, engagement
 * oversight, payout audit and review moderation.
 */
class AdminJobTeamController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'rating' => 'rating_avg',
            'earnings' => 'earnings_total',
            'engagements' => 'completed_engagements',
            'members' => 'members_count',
            'name' => 'name',
        ], 'newest');

        $filters = $this->filters($request);

        $teams = $this->filtered($request, $filters)
            ->when($sort !== 'newest', function (Builder $query) use ($sort): void {
                match ($sort) {
                    'name' => $query->orderBy('name'),
                    default => $query->orderByDesc($sort),
                };
            })
            ->when($sort === 'newest', fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = $this->stats();

        return view('admin.jobs.teams.index', compact('teams', 'stats', 'sort') + $filters);
    }

    public function show(Request $request, JobTeam $team): View
    {
        $team->load(['owner', 'activeMembers' => fn ($query) => $query->with('user')->orderByDesc('payout_bps')]);

        $engagementStatus = (string) $request->query('engagement_status', 'all');

        if (! in_array($engagementStatus, JobTeamEngagement::STATUSES, true)) {
            $engagementStatus = 'all';
        }

        $engagements = $team->engagements()
            ->with(['job', 'hireRequest', 'lead', 'applicant'])
            ->when($engagementStatus !== 'all', fn (Builder $query) => $query->where('status', $engagementStatus))
            ->latest('id')
            ->paginate(100, ['*'], 'engagements_page')
            ->withQueryString();

        $earnings = $team->earnings()
            ->with(['user', 'invoice'])
            ->latest('id')
            ->paginate(100, ['*'], 'earnings_page')
            ->withQueryString();

        $reviews = $team->reviews()
            ->with(['author', 'job'])
            ->latest('id')
            ->paginate(100, ['*'], 'reviews_page')
            ->withQueryString();

        $reviewCounts = $team->reviews()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $engagementCounts = $team->engagements()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totals = [
            'gross' => (int) $team->engagements()->sum('gross'),
            'fees' => (int) $team->engagements()->sum('platform_fee'),
            'earnings' => (int) $team->earnings()->sum('amount'),
            'open_engagements' => $team->engagements()->whereIn('status', [
                JobTeamEngagement::STATUS_APPLIED,
                JobTeamEngagement::STATUS_ACCEPTED,
                JobTeamEngagement::STATUS_IN_PROGRESS,
            ])->count(),
        ];

        $payoutPlan = app(JobTeamService::class)->payoutPlan($team);

        return view('admin.jobs.teams.show', compact(
            'team',
            'engagements',
            'earnings',
            'reviews',
            'reviewCounts',
            'engagementCounts',
            'engagementStatus',
            'totals',
            'payoutPlan',
        ));
    }

    public function verify(
        Request $request,
        JobTeam $team,
        JobTeamService $service,
        AuditLogger $audit,
    ): RedirectResponse {
        $verified = $request->has('verified') ? $request->boolean('verified') : true;

        $service->verify($team, $request->user(), $verified);

        $audit->log('admin.job_team_verified', $request->user(), $team, [
            'verified' => $verified,
        ]);

        return back()->with('status', $team->name.' is '.($verified ? 'verified' : 'no longer verified').'.');
    }

    public function suspend(
        Request $request,
        JobTeam $team,
        JobTeamService $service,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $service->suspend($team, $validated['reason'] ?? null);

        $audit->log('admin.job_team_suspended', $request->user(), $team, [
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', $team->name.' is suspended.');
    }

    public function reactivate(
        Request $request,
        JobTeam $team,
        JobTeamService $service,
        AuditLogger $audit,
    ): RedirectResponse {
        $service->reactivate($team);

        $audit->log('admin.job_team_reactivated', $request->user(), $team);

        return back()->with('status', $team->name.' is active again.');
    }

    public function moderateReview(
        Request $request,
        JobTeam $team,
        JobTeamReview $review,
        TeamEconomyService $economy,
        AuditLogger $audit,
    ): RedirectResponse {
        abort_unless((int) $review->team_id === (int) $team->id, 404);

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                JobTeamReview::STATUS_PUBLISHED,
                JobTeamReview::STATUS_HIDDEN,
            ])],
        ]);

        $economy->moderateReview($review, $validated['status'] === JobTeamReview::STATUS_PUBLISHED);

        $audit->log('admin.job_team_review_moderated', $request->user(), $review, [
            'team_id' => $team->id,
            'status' => $validated['status'],
        ]);

        return back()->with('status', 'Review #'.$review->id.' is now '.$validated['status'].'.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->filters($request);

        $rows = $this->filtered($request, $filters)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (JobTeam $team): array => [
                $team->id,
                $team->name,
                $team->slug,
                $team->profession,
                $team->owner?->displayName(),
                $team->owner?->phone,
                $team->city,
                $team->visibility,
                $team->is_active ? 'active' : 'inactive',
                $team->is_verified ? 'verified' : 'unverified',
                $team->suspended_at !== null ? 'suspended' : '',
                (int) $team->members_count,
                (int) $team->completed_engagements,
                (int) $team->earnings_total,
                round((float) $team->rating_avg, 2),
                (int) $team->reviews_count,
                optional($team->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.job_teams_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-crews-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Slug', 'Profession', 'Owner', 'Owner phone', 'City', 'Visibility', 'Status', 'Verification', 'Suspension', 'Members', 'Completed engagements', 'Earnings', 'Rating', 'Reviews', 'Created'],
            $rows,
        );
    }

    /**
     * @return array{q: string, profession: string, state: string, city: string, sort: string}
     */
    private function filters(Request $request): array
    {
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'inactive', 'verified', 'unverified', 'suspended', 'unlisted'], true)) {
            $state = 'all';
        }

        return [
            'q' => trim((string) $request->query('q')),
            'profession' => trim((string) $request->query('profession')),
            'city' => trim((string) $request->query('city')),
            'state' => $state,
            'sort' => (string) $request->query('sort', 'newest'),
        ];
    }

    /**
     * @param  array{q: string, profession: string, state: string, city: string}  $filters
     */
    private function filtered(Request $request, array $filters): Builder
    {
        return JobTeam::query()
            ->with('owner')
            ->withCount([
                'activeMembers as members_count',
                'engagements as engagements_count',
                'reviews as reviews_total',
            ])
            ->withSum('earnings as earnings_total', 'amount')
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.mb_strtolower($filters['q']).'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->whereRaw('lower(name) like ?', [$term])
                        ->orWhereRaw('lower(slug) like ?', [$term])
                        ->orWhereRaw('lower(headline) like ?', [$term])
                        ->orWhereHas('owner', function (Builder $query) use ($term): void {
                            $query->whereRaw('lower(name) like ?', [$term])
                                ->orWhere('phone', 'like', '%'.$term.'%');
                        });
                });
            })
            ->when($filters['profession'] !== '', fn (Builder $query) => $query->where('profession', $filters['profession']))
            ->when($filters['city'] !== '', fn (Builder $query) => $query->whereRaw('lower(city) like ?', ['%'.mb_strtolower($filters['city']).'%']))
            ->when($filters['state'] === 'active', fn (Builder $query) => $query->where('is_active', true)->whereNull('suspended_at'))
            ->when($filters['state'] === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($filters['state'] === 'verified', fn (Builder $query) => $query->where('is_verified', true))
            ->when($filters['state'] === 'unverified', fn (Builder $query) => $query->where('is_verified', false))
            ->when($filters['state'] === 'suspended', fn (Builder $query) => $query->whereNotNull('suspended_at'))
            ->when($filters['state'] === 'unlisted', fn (Builder $query) => $query->where('visibility', JobTeam::VISIBILITY_UNLISTED))
            ->when(($from = $request->query('from')) !== null && $from !== '', fn (Builder $query) => $query->where('created_at', '>=', $from.' 00:00:00'))
            ->when(($to = $request->query('to')) !== null && $to !== '', fn (Builder $query) => $query->where('created_at', '<=', $to.' 23:59:59'));
    }

    /**
     * @return array<string, int|float>
     */
    private function stats(): array
    {
        return [
            'total' => JobTeam::query()->count(),
            'active' => JobTeam::query()->where('is_active', true)->whereNull('suspended_at')->count(),
            'verified' => JobTeam::query()->where('is_verified', true)->count(),
            'suspended' => JobTeam::query()->whereNotNull('suspended_at')->count(),
            'members' => JobTeamMember::query()->where('status', JobTeam::STATUS_ACTIVE)->count(),
            'completed' => (int) JobTeam::query()->sum('completed_engagements'),
            'earnings' => (int) JobTeamEarning::query()->sum('amount'),
            'reviews' => JobTeamReview::query()->count(),
        ];
    }
}
