<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobPostingResource;
use App\Modules\Jobs\Models\JobAlert;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobSavedSearch;
use App\Modules\Jobs\Models\JobScreeningQuestion;
use App\Modules\Jobs\Models\SavedJob;
use App\Modules\Jobs\Services\CandidateProfileService;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Jobs\Services\JobDiscoveryService;
use App\Modules\Jobs\Services\JobScreeningService;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class JobPostingController extends Controller
{
    public function index(
        Request $request,
        JobBoardService $service,
        JobDiscoveryService $discovery,
    ): JsonResponse {
        $validated = $request->validate(
            JobSavedSearch::filterRules()
                + [
                    'sort' => ['nullable', Rule::in(['newest', 'salary', 'ending'])],
                    'before_id' => ['nullable', 'integer', 'min:1'],
                    'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
                ],
        );

        $viewer = $request->user();

        $query = JobPosting::query()
            ->visible()
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications');

        $discovery->decorate($query, $viewer);
        $discovery->filter($query, $validated, $viewer);

        $limit = (int) ($validated['limit'] ?? config('atutu.jobs.list_limit', 30));

        $query->orderByRaw(
            'CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until >= ?) THEN 1 ELSE 0 END DESC',
            [now()],
        );

        $discovery->sort($query, $validated['sort'] ?? 'newest', $this->likeTerm($validated['q'] ?? null));

        $postings = $query->limit($limit + 1)->get();
        $hasMore = $postings->count() > $limit;
        $withProof = filter_var($request->input('proof', false), FILTER_VALIDATE_BOOLEAN);

        return response()->json([
            'data' => $postings
                ->take($limit)
                ->map(function (JobPosting $posting) use ($request, $discovery, $viewer, $withProof): array {
                    if ($withProof) {
                        $posting->setAttribute('social_proof', $discovery->socialProof($posting, $viewer));
                    }

                    return (new JobPostingResource($posting))->resolve($request);
                })
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'fee' => $service->postingFee(),
            'currency' => $service->currency(),
        ]);
    }

    /**
     * The LIKE pattern used for relevance ordering, or null when no term was sent.
     */
    private function likeTerm(mixed $term): ?string
    {
        $term = trim((string) $term);

        return $term === '' ? null : '%'.addcslashes($term, '%_\\').'%';
    }

    public function meta(
        Request $request,
        JobBoardService $service,
        WalletService $wallets,
        JobDiscoveryService $discovery,
        JobScreeningService $screening,
        CandidateProfileService $profiles,
    ): JsonResponse {
        $viewer = $request->user();
        $open = JobPosting::query()->visible();

        $categoryCounts = (clone $open)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $typeCounts = (clone $open)
            ->selectRaw('employment_type, COUNT(*) as total')
            ->groupBy('employment_type')
            ->pluck('total', 'employment_type');

        $locations = (clone $open)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->selectRaw('location, COUNT(*) as total')
            ->groupBy('location')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row): array => ['value' => (string) $row->location, 'count' => (int) $row->total])
            ->values()
            ->all();

        $savedCount = SavedJob::query()->where('user_id', $viewer->id)->count();
        $alert = JobAlert::query()->where('user_id', $viewer->id)->first();

        $businesses = Business::query()
            ->where('is_active', true)
            ->whereHas('vendors', fn (Builder $query) => $query->where('user_id', $viewer->id))
            ->orderBy('name')
            ->get()
            ->map(fn (Business $business): array => [
                'id' => $business->id,
                'name' => $business->name,
                'slug' => $business->slug,
                'category' => $business->category,
                'logo_url' => $business->logo_url,
            ])
            ->values()
            ->all();

        $received = JobApplication::query()
            ->whereHas('job', fn (Builder $query) => $query->where('user_id', $viewer->id));

        $receivedCount = (clone $received)->count();
        $newReceivedCount = (clone $received)->whereNull('employer_viewed_at')->count();

        return response()->json([
            'data' => [
                'fee' => $service->postingFee(),
                'renew_fee' => $service->renewFee(),
                'featured_fee' => $service->featuredFee(),
                'featured_days' => $service->featuredDays(),
                'currency' => $service->currency(),
                'posting_days' => $service->defaultPostingDays(),
                'max_posting_days' => $service->maxPostingDays(),
                'wallet' => $wallets->summary($viewer),
                'categories' => array_map(
                    fn (string $category) => [
                        'value' => $category,
                        'label' => Str::headline($category),
                        'count' => (int) ($categoryCounts[$category] ?? 0),
                    ],
                    JobPosting::CATEGORIES,
                ),
                'employment_types' => array_map(
                    fn (string $type) => [
                        'value' => $type,
                        'label' => Str::headline($type),
                        'count' => (int) ($typeCounts[$type] ?? 0),
                    ],
                    JobPosting::EMPLOYMENT_TYPES,
                ),
                'locations' => $locations,
                'facets' => $discovery->facets($viewer),
                'easy_apply' => [
                    'enabled' => $screening->enabled(),
                    'max_questions' => $screening->maxQuestions(),
                    'resume_max_kb' => $profiles->resumes()->maxKb(),
                    'resume_extensions' => $profiles->resumeExtensions(),
                    'profile_ready' => $profiles->exists($viewer),
                ],
                'totals' => [
                    'open' => (clone $open)->count(),
                    'saved' => $savedCount,
                    'featured' => JobPosting::query()->featured()->count(),
                ],
                'saved_count' => $savedCount,
                'received_count' => $receivedCount,
                'new_received_count' => $newReceivedCount,
                'businesses' => $businesses,
                'alert' => $alert === null ? null : $this->alertPayload($alert),
                'application_statuses' => JobApplication::STATUSES,
                'interview_modes' => JobApplication::INTERVIEW_MODES,
            ],
        ]);
    }

    public function show(
        Request $request,
        JobPosting $job,
        JobDiscoveryService $discovery,
        JobScreeningService $screening,
    ): JsonResponse {
        $viewer = $request->user();

        // Closed postings stay reachable for their owner so applications and
        // the posting history remain available after the listing is closed.
        abort_if(! $job->isOpen() && ! $job->isOwnedBy($viewer), 404);

        if (! $job->isOwnedBy($viewer)) {
            $job->increment('views_count');
            $job->refresh();
            $discovery->recordView($viewer, $job);
        }

        $job->load([
            'employer',
            'business',
            'companyProfile',
            'screeningQuestions',
            'applications' => fn ($query) => $query
                ->where('user_id', $viewer->id)
                ->with(['certificates.course', 'certificates.business', 'certificates.issuer', 'answers']),
        ])->loadCount('applications');

        $job->setAttribute('has_applied', $job->applications->isNotEmpty());
        $job->setAttribute('is_saved', SavedJob::query()
            ->where('user_id', $viewer->id)
            ->where('job_posting_id', $job->id)
            ->exists());
        $job->setAttribute('social_proof', $discovery->socialProof($job, $viewer));

        $similar = JobPosting::query()
            ->visible()
            ->whereKeyNot($job->id)
            ->where('category', $job->category)
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications')
            ->withExists([
                'savedBy as is_saved' => fn (Builder $query) => $query
                    ->where('user_id', $viewer->id),
            ])
            ->orderByRaw(
                'CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until >= ?) THEN 1 ELSE 0 END DESC',
                [now()],
            )
            ->latest('id')
            ->limit(5)
            ->get();

        return response()->json([
            'data' => (new JobPostingResource($job))->resolve($request),
            'similar' => $similar
                ->map(fn (JobPosting $posting) => (new JobPostingResource($posting))->resolve($request))
                ->values()
                ->all(),
            'apply_options' => [
                'via' => $job->acceptsProfileApplications() ? 'profile' : 'external',
                'easy_apply' => $job->acceptsProfileApplications(),
                'resume_required' => (bool) $job->resume_required,
                'questions' => $screening->payload($job),
                'apply_url' => $job->apply_url,
            ],
        ]);
    }

    public function store(
        Request $request,
        JobBoardService $service,
        JobScreeningService $screening,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'business_id' => ['nullable', 'integer', 'exists:businesses,id'],
            'company' => ['nullable', 'string', 'max:160', 'required_without:business_id'],
            'category' => ['required', Rule::in(JobPosting::CATEGORIES)],
            'employment_type' => ['required', Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'workplace_type' => ['nullable', Rule::in(JobPosting::WORKPLACE_TYPES)],
            'seniority_level' => ['nullable', Rule::in(JobPosting::SENIORITY_LEVELS)],
            'location' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:20000'],
            'requirements' => ['nullable', 'string', 'max:20000'],
            'skills' => ['nullable', 'array', 'max:12'],
            'skills.*' => ['string', 'max:40'],
            'salary_min' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'salary_max' => ['nullable', 'integer', 'min:0', 'max:1000000000', 'gte:salary_min'],
            'is_remote' => ['nullable', 'boolean'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'apply_url' => ['nullable', 'url', 'max:500'],
            'easy_apply' => ['nullable', 'boolean'],
            'resume_required' => ['nullable', 'boolean'],
            'questions' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.jobs.easy_apply.max_questions', 8))],
            'questions.*.prompt' => ['required', 'string', 'max:200'],
            'questions.*.type' => ['nullable', Rule::in(JobScreeningQuestion::TYPES)],
            'questions.*.options' => ['nullable', 'array', 'max:10'],
            'questions.*.options.*' => ['string', 'max:120'],
            'questions.*.required' => ['nullable', 'boolean'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.$service->maxPostingDays()],
        ]);

        $posting = $service->create($request->user(), $validated);

        if (array_key_exists('questions', $validated)) {
            $screening->sync($posting, $validated['questions'] ?? []);
            $posting->load('screeningQuestions');
        }

        return response()->json([
            'data' => (new JobPostingResource($posting))->resolve($request),
        ], 201);
    }

    public function questions(
        Request $request,
        JobPosting $job,
        JobScreeningService $screening,
    ): JsonResponse {
        abort_unless($job->isOwnedBy($request->user()), 403);

        return response()->json([
            'data' => $screening->payload($job),
            'max' => $screening->maxQuestions(),
            'enabled' => $screening->enabled(),
        ]);
    }

    public function updateQuestions(
        Request $request,
        JobPosting $job,
        JobScreeningService $screening,
    ): JsonResponse {
        abort_unless($job->isOwnedBy($request->user()), 403);

        $validated = $request->validate([
            'questions' => [
                'required',
                'array',
                'max:'.max(1, (int) config('atutu.jobs.easy_apply.max_questions', 8)),
            ],
            'questions.*.prompt' => ['required', 'string', 'max:200'],
            'questions.*.type' => ['nullable', Rule::in(JobScreeningQuestion::TYPES)],
            'questions.*.options' => ['nullable', 'array', 'max:10'],
            'questions.*.options.*' => ['string', 'max:120'],
            'questions.*.required' => ['nullable', 'boolean'],
        ]);

        $screening->sync($job, $validated['questions']);

        return response()->json([
            'data' => $screening->payload($job->refresh()),
            'max' => $screening->maxQuestions(),
            'enabled' => $screening->enabled(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $postings = JobPosting::query()
            ->where('user_id', $request->user()->id)
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications')
            ->withCount([
                'savedBy as saved_count',
                'applications as shortlisted_count' => fn (Builder $query) => $query
                    ->where('status', JobApplication::STATUS_SHORTLISTED),
            ])
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $postings
                ->map(fn (JobPosting $posting) => (new JobPostingResource($posting))->resolve($request))
                ->all(),
        ]);
    }

    public function saved(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $query = SavedJob::query()
            ->where('user_id', $request->user()->id)
            ->with(['job' => fn ($query) => $query
                ->with(['employer', 'business', 'companyProfile'])
                ->withCount('applications')])
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $saved = $query->limit($limit + 1)->get();
        $hasMore = $saved->count() > $limit;

        return response()->json([
            'data' => $saved
                ->take($limit)
                ->filter(fn (SavedJob $row) => $row->job !== null)
                ->map(function (SavedJob $row) use ($request) {
                    $row->job->setAttribute('is_saved', true);

                    return (new JobPostingResource($row->job))->resolve($request);
                })
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function save(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        $count = $service->save($request->user(), $job);

        return response()->json([
            'data' => ['saved' => true, 'saved_count' => $count],
        ]);
    }

    public function unsave(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        $count = $service->unsave($request->user(), $job);

        return response()->json([
            'data' => ['saved' => false, 'saved_count' => $count],
        ]);
    }

    public function alerts(Request $request): JsonResponse
    {
        $alert = JobAlert::query()->where('user_id', $request->user()->id)->first();

        return response()->json([
            'data' => $alert === null ? $this->alertPayload(new JobAlert) : $this->alertPayload($alert),
        ]);
    }

    public function updateAlerts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'categories' => ['nullable', 'array', 'max:10'],
            'categories.*' => [Rule::in(JobPosting::CATEGORIES)],
            'employment_types' => ['nullable', 'array', 'max:10'],
            'employment_types.*' => [Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'keywords' => ['nullable', 'string', 'max:160'],
            'remote_only' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $alert = JobAlert::query()->updateOrCreate(
            ['user_id' => $request->user()->id],
            [
                'categories' => array_values($validated['categories'] ?? []),
                'employment_types' => array_values($validated['employment_types'] ?? []),
                'keywords' => trim((string) ($validated['keywords'] ?? '')) ?: null,
                'remote_only' => $request->boolean('remote_only'),
                'enabled' => $request->has('enabled') ? $request->boolean('enabled') : true,
            ],
        );

        return response()->json([
            'data' => $this->alertPayload($alert->refresh()),
        ]);
    }

    public function renew(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        $job = $service->renew($request->user(), $job);

        return response()->json([
            'data' => (new JobPostingResource($job))->resolve($request),
        ]);
    }

    public function repost(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        $copy = $service->repost($request->user(), $job);

        return response()->json([
            'data' => (new JobPostingResource($copy))->resolve($request),
        ], 201);
    }

    public function feature(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        $job = $service->feature($request->user(), $job);

        return response()->json([
            'data' => (new JobPostingResource($job))->resolve($request),
        ]);
    }

    public function close(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        abort_unless($job->isOwnedBy($request->user()), 403);

        $job = $service->close($job);

        $job->loadCount('applications');

        return response()->json([
            'data' => (new JobPostingResource($job))->resolve($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function alertPayload(JobAlert $alert): array
    {
        return [
            'categories' => $alert->categories ?? [],
            'employment_types' => $alert->employment_types ?? [],
            'keywords' => $alert->keywords,
            'remote_only' => (bool) $alert->remote_only,
            'enabled' => $alert->exists ? (bool) $alert->enabled : false,
            'last_notified_at' => optional($alert->last_notified_at)->toIso8601String(),
        ];
    }
}
