<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Jobs\Models\JobAlert;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobCompanyFollow;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\SavedJob;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminJobController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = $this->jobStats();

        $recentJobs = JobPosting::query()
            ->with(['employer', 'business'])
            ->withCount('applications')
            ->latest('id')
            ->limit(6)
            ->get();

        $pendingApplications = JobApplication::query()
            ->with(['job', 'user'])
            ->whereIn('status', [JobApplication::STATUS_SUBMITTED, JobApplication::STATUS_REVIEWING])
            ->latest('id')
            ->limit(6)
            ->get();

        $series = $this->dailySeries($request, 'job_postings', 'created_at', 'COUNT(*)', 14);

        $categoryItems = JobPosting::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->limit(6)
            ->get()
            ->map(fn ($row): array => [
                'label' => Str::headline((string) $row->category),
                'value' => (int) $row->total,
            ]);

        return view('admin.jobs.index', compact(
            'stats',
            'recentJobs',
            'pendingApplications',
            'series',
            'categoryItems',
        ));
    }

    public function postings(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $category = (string) $request->query('category', 'all');
        $employmentType = (string) $request->query('type', 'all');

        if (! in_array($state, ['all', 'open', 'closed', 'expired', 'featured'], true)) {
            $state = 'all';
        }

        if (! in_array($category, JobPosting::CATEGORIES, true)) {
            $category = 'all';
        }

        if (! in_array($employmentType, JobPosting::EMPLOYMENT_TYPES, true)) {
            $employmentType = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'applications' => 'applications_count',
            'salary' => 'salary_max',
            'ending' => 'expires_at',
        ], 'newest');

        $jobs = $this->filteredJobs($request, $search, $state, $category, $employmentType)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'applications', fn (Builder $q) => $q->orderByDesc('applications_count'))
            ->when($sort === 'salary', fn (Builder $q) => $q->orderByDesc('salary_max')->orderByDesc('salary_min'))
            ->when($sort === 'ending', fn (Builder $q) => $q->orderByRaw('expires_at IS NULL')->orderBy('expires_at'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = $this->jobStats();

        return view('admin.jobs.postings', compact(
            'jobs',
            'search',
            'state',
            'category',
            'employmentType',
            'sort',
            'stats',
        ));
    }

    public function employers(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $employers = User::query()
            ->whereHas('jobPostings')
            ->withCount([
                'jobPostings as postings_count',
                'jobPostings as open_postings_count' => fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now())),
                'jobPostings as featured_postings_count' => fn (Builder $query) => $query->where('is_featured', true),
                'jobPostings as business_postings_count' => fn (Builder $query) => $query->whereNotNull('business_id'),
            ])
            ->when($search !== '', fn (Builder $query) => $query->matchingSearch($search))
            ->orderByDesc('postings_count')
            ->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        $employerIds = $employers->getCollection()->modelKeys();

        $applicationCounts = $employerIds === []
            ? collect()
            : JobApplication::query()
                ->join('job_postings', 'job_postings.id', '=', 'job_applications.job_posting_id')
                ->whereIn('job_postings.user_id', $employerIds)
                ->selectRaw('job_postings.user_id as employer_id, COUNT(*) as total')
                ->groupBy('job_postings.user_id')
                ->pluck('total', 'employer_id');

        $employers->getCollection()->each(function (User $employer) use ($applicationCounts): void {
            $employer->setAttribute('applications_count', (int) ($applicationCounts[$employer->id] ?? 0));
        });

        $employerTotal = User::query()->whereHas('jobPostings')->count();
        $postingsTotal = JobPosting::query()->whereNotNull('user_id')->count();

        $stats = [
            'employers' => $employerTotal,
            'with_open' => User::query()
                ->whereHas('jobPostings', fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now())))
                ->count(),
            'postings' => $postingsTotal,
            'applications' => JobApplication::query()
                ->whereIn('job_posting_id', JobPosting::query()->whereNotNull('user_id')->select('id'))
                ->count(),
            'average' => $employerTotal > 0 ? round($postingsTotal / $employerTotal, 1) : 0,
        ];

        return view('admin.jobs.employers', compact('employers', 'stats', 'search'));
    }

    public function categories(): View
    {
        $rows = JobPosting::query()
            ->selectRaw(
                'category, COUNT(*) as total, '
                .'SUM(CASE WHEN is_active = 1 AND (expires_at IS NULL OR expires_at >= ?) THEN 1 ELSE 0 END) as open_total, '
                .'SUM(CASE WHEN is_featured = 1 THEN 1 ELSE 0 END) as featured_total',
                [now()],
            )
            ->groupBy('category')
            ->get()
            ->keyBy('category');

        $applicationCounts = JobApplication::query()
            ->join('job_postings', 'job_postings.id', '=', 'job_applications.job_posting_id')
            ->selectRaw('job_postings.category as category, COUNT(*) as total')
            ->groupBy('job_postings.category')
            ->pluck('total', 'category');

        $categories = collect(JobPosting::CATEGORIES)
            ->map(function (string $category) use ($rows, $applicationCounts): array {
                $row = $rows->get($category);

                return [
                    'value' => $category,
                    'label' => Str::headline($category),
                    'postings' => (int) ($row->total ?? 0),
                    'open' => (int) ($row->open_total ?? 0),
                    'featured' => (int) ($row->featured_total ?? 0),
                    'applications' => (int) ($applicationCounts[$category] ?? 0),
                ];
            })
            ->sortByDesc('postings')
            ->values();

        $stats = [
            'categories' => $categories->where('postings', '>', 0)->count(),
            'postings' => (int) $categories->sum('postings'),
            'open' => (int) $categories->sum('open'),
            'applications' => (int) $categories->sum('applications'),
            'peak' => (int) ($categories->max('postings') ?? 0),
        ];

        return view('admin.jobs.categories', compact('categories', 'stats'));
    }

    public function companies(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $industry = trim((string) $request->query('industry'));
        $status = (string) $request->query('status', 'all');

        $base = fn (): Builder => JobCompany::query()
            ->with(['business', 'creator'])
            ->withCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()])
            ->withCount('follows')
            ->withCount('postings');

        $companies = $base()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $inner) use ($search): void {
                $term = '%'.addcslashes($search, '%_\\').'%';
                $inner->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhere('industry', 'like', $term)
                    ->orWhere('headquarters', 'like', $term);
            }))
            ->when($industry !== '', fn (Builder $query) => $query->where('industry', $industry))
            ->when($status === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($status === 'verified', fn (Builder $query) => $query->whereNotNull('verified_at'))
            ->when($status === 'unverified', fn (Builder $query) => $query->whereNull('verified_at'))
            ->orderByDesc('open_postings_count')
            ->orderByDesc('follows_count')
            ->orderBy('name')
            ->paginate(100)
            ->withQueryString();

        $industries = JobCompany::query()
            ->whereNotNull('industry')
            ->where('industry', '!=', '')
            ->selectRaw('industry, COUNT(*) as total')
            ->groupBy('industry')
            ->orderByDesc('total')
            ->limit(20)
            ->get();

        $stats = [
            'companies' => JobCompany::query()->count(),
            'active' => JobCompany::query()->where('is_active', true)->count(),
            'verified' => JobCompany::query()->whereNotNull('verified_at')->count(),
            'with_open' => JobCompany::query()
                ->where('is_active', true)
                ->whereHas('postings', fn (Builder $query) => $query->visible())
                ->count(),
            'followers' => JobCompanyFollow::query()->count(),
            'easy_apply' => JobPosting::query()->where('easy_apply', true)->visible()->count(),
        ];

        return view('admin.jobs.companies', compact('companies', 'industries', 'stats', 'search', 'industry', 'status'));
    }

    public function toggleCompany(Request $request, JobCompany $company, AuditLogger $audit): RedirectResponse
    {
        $company->forceFill(['is_active' => ! $company->is_active])->save();

        $audit->log('admin.job_company_updated', $request->user(), $company, [
            'is_active' => $company->is_active,
        ]);

        return back()->with('status', 'Company page #'.$company->id.' is now '.($company->is_active ? 'public' : 'hidden').'.');
    }

    public function verifyCompany(Request $request, JobCompany $company, AuditLogger $audit): RedirectResponse
    {
        $company->forceFill(['verified_at' => $company->isVerified() ? null : now()])->save();

        $audit->log('admin.job_company_updated', $request->user(), $company, [
            'verified_at' => optional($company->verified_at)->toIso8601String(),
        ]);

        return back()->with('status', 'Company page #'.$company->id.' '.($company->isVerified() ? 'verified.' : 'lost its badge.'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $postingsWindow = JobPosting::query()->whereBetween('created_at', [$from, $to]);
        $applicationsWindow = JobApplication::query()->whereBetween('created_at', [$from, $to]);

        $stats = [
            'postings' => (clone $postingsWindow)->count(),
            'featured' => (clone $postingsWindow)->where('is_featured', true)->count(),
            'employers' => (clone $postingsWindow)->whereNotNull('user_id')->distinct()->count('user_id'),
            'applications' => (clone $applicationsWindow)->count(),
            'hired' => (clone $applicationsWindow)->where('status', JobApplication::STATUS_HIRED)->count(),
        ];

        $stats['hire_rate'] = $stats['applications'] > 0
            ? (int) round($stats['hired'] / $stats['applications'] * 100)
            : 0;
        $stats['applications_per_posting'] = $stats['postings'] > 0
            ? round($stats['applications'] / $stats['postings'], 1)
            : 0;

        $postingSeries = $this->dailySeries($request, 'job_postings', 'created_at', 'COUNT(*)', 30);
        $applicationSeries = $this->dailySeries($request, 'job_applications', 'created_at', 'COUNT(*)', 30);

        $statusCounts = JobApplication::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusItems = collect(JobApplication::STATUSES)->map(fn (string $status): array => [
            'label' => ucfirst($status),
            'value' => (int) ($statusCounts[$status] ?? 0),
        ]);

        $topEmployers = JobPosting::query()
            ->join('job_applications', 'job_applications.job_posting_id', '=', 'job_postings.id')
            ->whereBetween('job_applications.created_at', [$from, $to])
            ->whereNotNull('job_postings.user_id')
            ->selectRaw('job_postings.user_id as employer_id, COUNT(*) as total')
            ->groupBy('job_postings.user_id')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        $employerNames = User::query()
            ->whereKey($topEmployers->pluck('employer_id'))
            ->get()
            ->keyBy('id');

        $employerItems = $topEmployers->map(fn ($row): array => [
            'label' => $employerNames[$row->employer_id]?->displayName() ?? 'Deleted employer',
            'value' => (int) $row->total,
        ]);

        $categoryItems = (clone $postingsWindow)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->map(fn ($row): array => [
                'label' => Str::headline((string) $row->category),
                'value' => (int) $row->total,
            ]);

        $topPostings = JobPosting::query()
            ->withCount(['applications' => fn (Builder $query) => $query->whereBetween('created_at', [$from, $to])])
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('applications_count')
            ->limit(8)
            ->get();

        return view('admin.jobs.reports', compact(
            'from',
            'to',
            'stats',
            'postingSeries',
            'applicationSeries',
            'statusItems',
            'employerItems',
            'categoryItems',
            'topPostings',
        ));
    }

    public function settings(): View
    {
        $values = [
            'posting_fee' => (int) config('atutu.jobs.posting_fee', 0),
            'posting_days' => (int) config('atutu.jobs.posting_days', 30),
            'renew_fee' => (int) config('atutu.jobs.renew_fee', 5000),
            'featured_fee' => (int) config('atutu.jobs.featured_fee', 15000),
            'featured_days' => (int) config('atutu.jobs.featured_days', 14),
            'expiry_reminder_days' => (int) config('atutu.jobs.expiry_reminder_days', 3),
        ];

        $limits = [
            'currency' => (string) config('atutu.jobs.currency', 'MMK'),
            'max_posting_days' => (int) config('atutu.jobs.max_posting_days', 90),
            'list_limit' => (int) config('atutu.jobs.list_limit', 30),
            'alert_limit' => (int) config('atutu.jobs.alert_limit', 200),
        ];

        $stats = [
            'active' => JobPosting::query()->where('is_active', true)->count(),
            'expiring' => JobPosting::query()
                ->where('is_active', true)
                ->whereNotNull('expires_at')
                ->whereBetween('expires_at', [now(), now()->addDays(7)])
                ->count(),
            'fees' => (int) JobPosting::query()->sum('fee_paid'),
            'saved' => SavedJob::query()->count(),
            'alerts' => JobAlert::query()->where('enabled', true)->count(),
        ];

        return view('admin.jobs.settings', compact('values', 'limits', 'stats'));
    }

    public function updateSettings(
        Request $request,
        SettingsRepository $settings,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'posting_fee' => ['required', 'integer', 'min:0', 'max:10000000'],
            'posting_days' => ['required', 'integer', 'min:1', 'max:365'],
            'renew_fee' => ['required', 'integer', 'min:0', 'max:10000000'],
            'featured_fee' => ['required', 'integer', 'min:0', 'max:10000000'],
            'featured_days' => ['required', 'integer', 'min:1', 'max:90'],
            'expiry_reminder_days' => ['required', 'integer', 'min:1', 'max:30'],
        ]);

        $settings->setMany([
            'jobs.posting_fee' => $validated['posting_fee'],
            'jobs.posting_days' => $validated['posting_days'],
            'jobs.renew_fee' => $validated['renew_fee'],
            'jobs.featured_fee' => $validated['featured_fee'],
            'jobs.featured_days' => $validated['featured_days'],
            'jobs.expiry_reminder_days' => $validated['expiry_reminder_days'],
        ], 'jobs');

        $audit->log('settings.updated', $request->user(), null, [
            'group' => 'jobs',
            'fields' => array_keys($validated),
        ]);

        return redirect()
            ->route('admin.jobs.settings')
            ->with('status', 'Job board settings saved.');
    }

    private function jobStats(): array
    {
        return [
            'total' => JobPosting::query()->count(),
            'open' => JobPosting::query()->where('is_active', true)
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->count(),
            'expired' => JobPosting::query()->whereNotNull('expires_at')->where('expires_at', '<', now())->count(),
            'featured' => JobPosting::query()->featured()->count(),
            'applications' => JobApplication::query()->count(),
            'employers' => JobPosting::query()->whereNotNull('user_id')->distinct()->count('user_id'),
            'pending_applications' => JobApplication::query()
                ->whereIn('status', [JobApplication::STATUS_SUBMITTED, JobApplication::STATUS_REVIEWING])
                ->count(),
            'hired' => JobApplication::query()->where('status', JobApplication::STATUS_HIRED)->count(),
            'saved' => SavedJob::query()->count(),
            'alerts' => JobAlert::query()->where('enabled', true)->count(),
        ];
    }

    public function applications(Request $request): View
    {
        [$search, $status, $jobId] = $this->applicationFilters($request);

        $applications = $this->filteredApplications($request, $search, $status, $jobId)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = JobApplication::query()
            ->when($jobId > 0, fn (Builder $query) => $query->where('job_posting_id', $jobId))
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = ['total' => (int) $statusCounts->sum()];

        foreach (JobApplication::STATUSES as $option) {
            $stats[$option] = (int) ($statusCounts[$option] ?? 0);
        }

        $jobOptions = JobPosting::query()
            ->whereHas('applications')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'title', 'company']);

        return view('admin.jobs.applications', compact(
            'applications',
            'search',
            'status',
            'jobId',
            'stats',
            'jobOptions',
        ));
    }

    public function exportApplications(Request $request, AuditLogger $audit): StreamedResponse
    {
        [$search, $status, $jobId] = $this->applicationFilters($request);

        $rows = $this->filteredApplications($request, $search, $status, $jobId)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (JobApplication $application) => [
                $application->id,
                $application->job?->title,
                $application->job?->company,
                $application->user?->displayName(),
                $application->user?->email,
                $application->status,
                Str::limit((string) $application->cover_letter, 500),
                Str::limit((string) $application->employer_notes, 500),
                optional($application->interview_at)->toDateTimeString(),
                $application->interview_mode,
                $application->interview_location,
                optional($application->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.job_applications_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
            'job_posting_id' => $jobId > 0 ? $jobId : null,
        ]);

        return $this->csvDownload(
            'atutu-job-applications-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Job', 'Company', 'Applicant', 'Email', 'Status', 'Cover letter', 'Employer notes', 'Interview at', 'Interview mode', 'Interview location', 'Applied'],
            $rows,
        );
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $category = (string) $request->query('category', 'all');
        $employmentType = (string) $request->query('type', 'all');

        $rows = $this->filteredJobs(
            $request,
            $search,
            in_array($state, ['all', 'open', 'closed', 'expired', 'featured'], true) ? $state : 'all',
            in_array($category, JobPosting::CATEGORIES, true) ? $category : 'all',
            in_array($employmentType, JobPosting::EMPLOYMENT_TYPES, true) ? $employmentType : 'all',
        )
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (JobPosting $job) => [
                $job->id,
                $job->title,
                $job->company,
                $job->business?->name,
                $job->employer?->displayName(),
                $job->category,
                $job->employment_type,
                $job->location,
                $job->is_remote ? 'remote' : 'onsite',
                (int) $job->applications_count,
                $job->is_featured ? 'featured' : '',
                $job->is_active ? 'active' : 'closed',
                optional($job->expires_at)->toDateTimeString(),
                optional($job->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.job_postings_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
            'category' => $category,
            'type' => $employmentType,
        ]);

        return $this->csvDownload(
            'atutu-jobs-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Title', 'Company', 'Business', 'Employer', 'Category', 'Employment type', 'Location', 'Remote', 'Applications', 'Featured', 'Status', 'Expires', 'Created'],
            $rows,
        );
    }

    public function show(Request $request, JobPosting $job): View
    {
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, JobApplication::STATUSES, true)) {
            $status = 'all';
        }

        $job->load(['employer', 'business', 'payment'])->loadCount('applications');

        $applications = $job->applications()
            ->with('user')
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = $job->applications()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('admin.jobs.show', compact('job', 'applications', 'status', 'statusCounts'));
    }

    public function edit(JobPosting $job): View
    {
        $job->load(['employer', 'business']);

        return view('admin.jobs.form', compact('job'));
    }

    public function update(Request $request, JobPosting $job, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'company' => ['required', 'string', 'max:160'],
            'category' => ['required', Rule::in(JobPosting::CATEGORIES)],
            'employment_type' => ['required', Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'location' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:20000'],
            'requirements' => ['nullable', 'string', 'max:20000'],
            'skills' => ['nullable', 'string', 'max:600'],
            'salary_min' => ['nullable', 'integer', 'min:0'],
            'salary_max' => ['nullable', 'integer', 'min:0', Rule::when($request->filled('salary_min'), ['gte:salary_min'])],
            'currency' => ['required', 'string', 'size:3'],
            'is_remote' => ['sometimes', 'boolean'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'apply_url' => ['nullable', 'url', 'max:500'],
            'expires_at' => ['nullable', 'date'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['currency'] = strtoupper($validated['currency']);
        $validated['is_remote'] = $request->boolean('is_remote');
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['is_active'] = $request->boolean('is_active');
        $validated['skills'] = $this->parseSkills($request->input('skills'));

        $job->forceFill($validated)->save();

        $audit->log('admin.job_posting_updated', $request->user(), $job, [
            'via' => 'admin_edit_form',
        ]);

        return redirect()
            ->route('admin.jobs.show', $job)
            ->with('status', 'Job posting #'.$job->id.' updated.');
    }

    public function toggleActive(Request $request, JobPosting $job, AuditLogger $audit): RedirectResponse
    {
        $job->forceFill(['is_active' => ! $job->is_active])->save();

        $audit->log('admin.job_posting_updated', $request->user(), $job, [
            'is_active' => $job->is_active,
        ]);

        return back()->with('status', 'Job posting #'.$job->id.' is now '.($job->is_active ? 'open' : 'closed').'.');
    }

    public function toggleFeatured(Request $request, JobPosting $job, AuditLogger $audit): RedirectResponse
    {
        $job->forceFill([
            'is_featured' => ! $job->is_featured,
            'featured_until' => null,
        ])->save();

        $audit->log('admin.job_posting_updated', $request->user(), $job, [
            'is_featured' => $job->is_featured,
        ]);

        return back()->with('status', 'Job posting #'.$job->id.' '.($job->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function updateApplicationStatus(
        Request $request,
        JobPosting $job,
        int $application,
        JobBoardService $service,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in(JobApplication::STATUSES)],
        ]);

        $model = $job->applications()->with(['job', 'user'])->findOrFail($application);
        $previous = $model->status;

        $service->setApplicationStatus($model, $validated['status']);

        $audit->log('admin.job_application_updated', $request->user(), $model, [
            'from' => $previous,
            'to' => $model->status,
        ]);

        return back()->with('status', 'Application #'.$model->id.' is now '.$model->status.'.');
    }

    public function bulk(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['close', 'reopen', 'feature', 'unfeature', 'extend', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $jobs = JobPosting::query()->whereKey($this->selectedIds($request))->get();
        $action = $validated['action'];
        $days = max(1, (int) config('atutu.jobs.posting_days', 30));

        foreach ($jobs as $job) {
            switch ($action) {
                case 'close':
                    $job->forceFill(['is_active' => false])->save();
                    break;
                case 'reopen':
                    $job->forceFill([
                        'is_active' => true,
                        'expires_at' => $job->expires_at !== null && $job->expires_at->isPast()
                            ? now()->addDays($days)
                            : $job->expires_at,
                    ])->save();
                    break;
                case 'feature':
                    $job->forceFill(['is_featured' => true, 'featured_until' => null])->save();
                    break;
                case 'unfeature':
                    $job->forceFill(['is_featured' => false, 'featured_until' => null])->save();
                    break;
                case 'extend':
                    $base = $job->expires_at !== null && $job->expires_at->isFuture() ? $job->expires_at : now();
                    $job->forceFill(['expires_at' => $base->copy()->addDays($days)])->save();
                    break;
                case 'delete':
                    $job->delete();
                    break;
            }
        }

        $audit->log('admin.job_postings_bulk', $request->user(), null, [
            'action' => $action,
            'ids' => $jobs->modelKeys(),
        ]);

        return back()->with('status', Str::headline($action).' applied to '.$jobs->count().' posting(s).');
    }

    public function destroy(Request $request, JobPosting $job, AuditLogger $audit): RedirectResponse
    {
        $id = $job->id;
        $job->delete();

        $audit->log('admin.job_posting_deleted', $request->user(), null, ['job_posting_id' => $id]);

        return redirect()
            ->route('admin.jobs.postings')
            ->with('status', 'Job posting #'.$id.' deleted.');
    }

    private function filteredJobs(
        Request $request,
        string $search,
        string $state,
        string $category,
        string $employmentType,
    ): Builder {
        $query = JobPosting::query()
            ->with(['employer', 'business'])
            ->withCount('applications')
            ->when($state === 'open', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now())))
            ->when($state === 'closed', fn (Builder $query) => $query->where('is_active', false))
            ->when($state === 'expired', fn (Builder $query) => $query
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', now()))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('company', 'like', "%{$search}%")
                        ->orWhere('location', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('employer', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($employmentType !== 'all', fn (Builder $query) => $query->where('employment_type', $employmentType));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function applicationFilters(Request $request): array
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $jobId = (int) $request->query('job', 0);

        if (! in_array($status, JobApplication::STATUSES, true)) {
            $status = 'all';
        }

        return [$search, $status, $jobId];
    }

    private function filteredApplications(Request $request, string $search, string $status, int $jobId): Builder
    {
        $query = JobApplication::query()
            ->with(['job', 'user'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($jobId > 0, fn (Builder $query) => $query->where('job_posting_id', $jobId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        })
                        ->orWhereHas('job', function (Builder $query) use ($search): void {
                            $query->where('title', 'like', "%{$search}%")
                                ->orWhere('company', 'like', "%{$search}%");
                        });
                });
            });

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return list<string>
     */
    private function parseSkills(mixed $value): array
    {
        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $skills = array_map(
            static fn (string $skill): string => mb_substr(mb_strtolower(trim($skill)), 0, 40),
            explode(',', $value),
        );

        return array_values(array_slice(array_unique(array_filter(
            $skills,
            static fn (string $skill): bool => $skill !== '',
        )), 0, 12));
    }
}
