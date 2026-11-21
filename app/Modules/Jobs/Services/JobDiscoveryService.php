<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobCandidateExperience;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobCompanyFollow;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobRecentView;
use App\Modules\Jobs\Models\JobSavedSearch;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobDiscoveryService
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function recommendLimit(): int
    {
        return max(1, (int) config('atutu.jobs.discovery.recommend_limit', 12));
    }

    public function savedSearchLimit(): int
    {
        return max(1, (int) config('atutu.jobs.discovery.saved_search_limit', 20));
    }

    /**
     * Viewer-specific flags every LinkedIn-style job card needs.
     */
    public function decorate(Builder $query, ?User $viewer): Builder
    {
        if ($viewer === null) {
            return $query;
        }

        return $query->withExists([
            'savedBy as is_saved' => fn (Builder $inner) => $inner->where('user_id', $viewer->id),
            'applications as has_applied' => fn (Builder $inner) => $inner->where('user_id', $viewer->id),
        ]);
    }

    /**
     * Apply the LinkedIn search facets to a postings query.
     *
     * @param  array<string, mixed>  $filters
     */
    public function filter(Builder $query, array $filters, ?User $viewer): Builder
    {
        $term = null;

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('title', 'like', $term)
                    ->orWhere('company', 'like', $term)
                    ->orWhere('location', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('skills', 'like', $term)
                    ->orWhereHas('companyProfile', fn (Builder $company) => $company
                        ->where('name', 'like', $term)
                        ->orWhere('industry', 'like', $term));
            });
        }

        if (isset($filters['skill']) && trim((string) $filters['skill']) !== '') {
            $query->whereJsonContains('skills', Str::lower(trim((string) $filters['skill'])));
        }

        if (isset($filters['category'])) {
            $query->where('category', (string) $filters['category']);
        }

        if (isset($filters['type'])) {
            $query->where('employment_type', (string) $filters['type']);
        }

        if (isset($filters['location']) && trim((string) $filters['location']) !== '') {
            $query->where('location', 'like', '%'.addcslashes(trim((string) $filters['location']), '%_\\').'%');
        }

        if (array_key_exists('remote', $filters)) {
            $query->where('is_remote', filter_var($filters['remote'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['workplace'])) {
            $workplace = (string) $filters['workplace'];

            $query->where(function (Builder $inner) use ($workplace): void {
                $inner->where('workplace_type', $workplace);

                if ($workplace === JobPosting::WORKPLACE_REMOTE) {
                    $inner->orWhere('is_remote', true);
                }

                if ($workplace === JobPosting::WORKPLACE_ONSITE) {
                    // A legacy row can still carry the remote switch, and the
                    // card then reads "Remote" — keep it out of on-site results.
                    $inner->where('is_remote', false);
                }
            });
        }

        if (isset($filters['seniority'])) {
            $query->where('seniority_level', (string) $filters['seniority']);
        }

        if (isset($filters['company_id'])) {
            $query->where('job_company_id', (int) $filters['company_id']);
        }

        if (isset($filters['posted'])) {
            $days = max(1, (int) $filters['posted']);
            $query->where('created_at', '>=', Carbon::now()->subDays($days)->startOfDay());
        }

        if (isset($filters['salary_min'])) {
            $floor = max(0, (int) $filters['salary_min']);

            $query->where(function (Builder $inner) use ($floor): void {
                $inner->where('salary_max', '>=', $floor)
                    ->orWhere('salary_min', '>=', $floor);
            });
        }

        if (array_key_exists('easy_apply', $filters)) {
            $query->where('easy_apply', filter_var($filters['easy_apply'], FILTER_VALIDATE_BOOLEAN));
        }

        if (array_key_exists('featured', $filters)) {
            filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN)
                ? $query->featured()
                : $query->where('is_featured', false);
        }

        if (array_key_exists('following', $filters) && filter_var($filters['following'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('job_company_id', $this->followedCompanyIds($viewer));
        }

        if (array_key_exists('exclude_applied', $filters) && filter_var($filters['exclude_applied'], FILTER_VALIDATE_BOOLEAN)) {
            // whereNotHas() takes the operator before the callback, so the
            // scoped variant is the one that can carry the viewer constraint.
            $query->whereDoesntHave('applications', fn (Builder $inner) => $inner->where('user_id', $viewer?->id ?? 0));
        }

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function sort(Builder $query, ?string $sort, ?string $term): Builder
    {
        match ($sort) {
            'salary' => $query->orderByDesc('salary_max')->orderByDesc('salary_min'),
            'ending' => $query->orderByRaw('expires_at IS NULL')->orderBy('expires_at'),
            default => $term === null
                ? $query->latest('id')
                : $query->orderByRaw(
                    'CASE WHEN LOWER(title) LIKE ? THEN 0 WHEN LOWER(company) LIKE ? THEN 1 ELSE 2 END',
                    [$term, $term],
                )->latest('id'),
        };

        return $query;
    }

    /**
     * A personalised feed with the reason each job surfaced.
     *
     * @return list<array{posting: JobPosting, score: int, reason: string}>
     */
    public function recommended(User $viewer, ?int $limit = null): array
    {
        $limit = max(1, $limit ?? $this->recommendLimit());
        $profile = JobCandidateProfile::query()->where('user_id', $viewer->id)->first();

        $appliedIds = JobApplication::query()->where('user_id', $viewer->id)->pluck('job_posting_id');
        $recent = JobRecentView::query()
            ->where('user_id', $viewer->id)
            ->latest('viewed_at')
            ->limit(20)
            ->with('posting')
            ->get();

        $window = max(1, (int) config('atutu.jobs.discovery.window_days', 30));
        $pool = max($limit, (int) config('atutu.jobs.discovery.candidate_pool', 120));

        $postings = JobPosting::query()
            ->visible()
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications')
            ->where('user_id', '!=', $viewer->id)
            ->where('created_at', '>=', Carbon::now()->subDays($window))
            ->when($appliedIds->isNotEmpty(), fn (Builder $query) => $query->whereNotIn('id', $appliedIds->all()))
            ->orderByDesc('id')
            ->limit($pool)
            ->get();

        $followed = $this->followedCompanyIds($viewer);
        $viewedCategories = $recent->map(fn (JobRecentView $view) => $view->posting?->category)->filter()->unique();
        $viewedSkills = $recent
            ->flatMap(fn (JobRecentView $view) => (array) ($view->posting?->skills ?? []))
            ->map(fn (string $skill) => Str::lower($skill))
            ->unique();

        $profileSkills = collect((array) ($profile?->skills ?? []))->map(fn ($skill) => Str::lower((string) $skill));

        $scored = [];

        foreach ($postings as $posting) {
            $score = 0;
            $reasons = [];

            $skills = collect((array) ($posting->skills ?? []))->map(fn ($skill) => Str::lower((string) $skill));
            $matches = $profileSkills->intersect($skills)->count();

            if ($matches > 0) {
                $score += min(36, $matches * 9);
                $reasons[] = $matches.' '.($matches === 1 ? 'skill' : 'skills').' on your profile';
            }

            if ($profile !== null && in_array($posting->category, (array) ($profile->open_to_categories ?? []), true)) {
                $score += 22;
                $reasons[] = 'A role you are open to';
            }

            if ($profile !== null
                && $posting->workplace() !== ''
                && in_array($posting->workplace(), (array) ($profile->open_to_workplaces ?? []), true)) {
                $score += 10;
            }

            if ($profile !== null
                && $posting->location !== null
                && $profile->location !== null
                && Str::lower(trim((string) $posting->location)) === Str::lower(trim((string) $profile->location))) {
                $score += 12;
                $reasons[] = 'In '.$posting->location;
            }

            $expectation = $profile?->salary_expectation_min;

            if ($expectation !== null && (int) $posting->salary_max >= (int) $expectation) {
                $score += 12;
                $reasons[] = 'Meets your salary expectation';
            }

            if ($posting->job_company_id !== null && $followed->contains($posting->job_company_id)) {
                $score += 18;
                $reasons[] = 'You follow '.$posting->company;
            }

            if ($viewedCategories->contains($posting->category)) {
                $score += 14;
                $reasons[] = 'Because you viewed similar roles';
            }

            $overlap = $skills->intersect($viewedSkills)->count();

            if ($overlap > 0) {
                $score += min(16, $overlap * 8);
            }

            if ($posting->isFeaturedNow()) {
                $score += 5;
            }

            $age = (int) Carbon::now()->diffInDays($posting->created_at, false);
            $score += max(0, 15 - max(0, $age));

            if ($posting->easy_apply) {
                $score += 6;
                $reasons[] = 'Apply with your profile';
            }

            $scored[] = [
                'posting' => $posting,
                'score' => $score,
                'reason' => $reasons === [] ? 'New in '.$posting->company : $reasons[0],
            ];
        }

        usort($scored, fn (array $left, array $right): int => [$right['score'], $right['posting']->id]
            <=> [$left['score'], $left['posting']->id]);

        return array_slice($scored, 0, $limit);
    }

    public function recordView(User $viewer, JobPosting $posting): void
    {
        JobRecentView::query()->updateOrCreate(
            [
                'user_id' => $viewer->id,
                'job_posting_id' => $posting->id,
            ],
            ['viewed_at' => now()],
        );
    }

    /**
     * The "social proof" line LinkedIn shows under a job: who you know works
     * there and who already applied through Atutu.
     *
     * @return array<string, mixed>
     */
    public function socialProof(JobPosting $posting, User $viewer): array
    {
        $companyId = $posting->job_company_id;

        if ($companyId === null) {
            return $this->emptyProof();
        }

        $connections = $this->connectionIds($viewer);

        $viewedLastWeek = JobRecentView::query()
            ->where('job_posting_id', $posting->id)
            ->where('viewed_at', '>=', Carbon::now()->subWeek())
            ->count();

        $appliedLastDay = JobApplication::query()
            ->where('job_posting_id', $posting->id)
            ->where('created_at', '>=', Carbon::now()->subDay())
            ->count();

        $base = [
            'work_here' => [],
            'work_here_count' => 0,
            'applied_count' => 0,
            'viewed_last_week' => $viewedLastWeek,
            'applied_last_day' => $appliedLastDay,
        ];

        if ($connections->isEmpty()) {
            return $base;
        }

        $profileIds = JobCandidateProfile::query()
            ->whereIn('user_id', $connections)
            ->pluck('id', 'user_id');

        $experiences = $profileIds->isEmpty()
            ? collect()
            : JobCandidateExperience::query()
                ->where('job_company_id', $companyId)
                ->where('is_current', true)
                ->whereIn('job_candidate_profile_id', $profileIds->values()->all())
                ->get();

        $titles = $experiences
            ->map(fn (JobCandidateExperience $experience): array => [
                'user_id' => (int) $experience->job_candidate_profile_id,
                'title' => $experience->title,
            ]);

        $profileToUser = $profileIds->flip();

        $people = $titles
            ->map(function (array $row) use ($profileToUser): ?array {
                $userId = $profileToUser->get($row['user_id']);

                if ($userId === null) {
                    return null;
                }

                return ['id' => (int) $userId, 'title' => $row['title']];
            })
            ->filter()
            ->unique('id')
            ->values();

        $users = User::query()
            ->whereIn('id', $people->pluck('id')->all())
            ->get()
            ->keyBy('id');

        $limit = max(1, (int) config('atutu.jobs.discovery.proof_limit', 3));

        $appliedCount = JobApplication::query()
            ->whereIn('user_id', $connections)
            ->whereHas('job', fn (Builder $job) => $job->where('job_company_id', $companyId))
            ->distinct()
            ->count('user_id');

        return array_merge($base, [
            'work_here' => $people->take($limit)
                ->map(function (array $person) use ($users): ?array {
                    $user = $users->get($person['id']);

                    if ($user === null) {
                        return null;
                    }

                    return [
                        'id' => $user->id,
                        'name' => $user->displayName(),
                        'username' => $user->username,
                        'avatar_url' => $user->avatar_url,
                        'title' => $person['title'],
                    ];
                })
                ->filter()
                ->values()
                ->all(),
            'work_here_count' => $people->count(),
            'applied_count' => $appliedCount,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function companyProof(JobCompany $company, User $viewer): array
    {
        $connections = $this->connectionIds($viewer);
        $limit = max(1, (int) config('atutu.jobs.discovery.proof_limit', 3));

        if ($connections->isEmpty()) {
            return ['work_here' => [], 'work_here_count' => 0, 'applied_count' => 0];
        }

        $profileIds = JobCandidateProfile::query()->whereIn('user_id', $connections)->pluck('id');

        $experiences = $profileIds->isEmpty()
            ? collect()
            : JobCandidateExperience::query()
                ->where('job_company_id', $company->id)
                ->where('is_current', true)
                ->whereIn('job_candidate_profile_id', $profileIds->all())
                ->with('profile.user')
                ->get();

        $people = $experiences
            ->map(fn (JobCandidateExperience $experience) => $experience->profile?->user)
            ->filter()
            ->unique('id')
            ->values();

        $applied = JobApplication::query()
            ->whereIn('user_id', $connections)
            ->whereHas('job', fn (Builder $job) => $job->where('job_company_id', $company->id))
            ->distinct()
            ->count('user_id');

        return [
            'work_here' => $people->take($limit)
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->displayName(),
                    'username' => $user->username,
                    'avatar_url' => $user->avatar_url,
                ])
                ->values()
                ->all(),
            'work_here_count' => $people->count(),
            'applied_count' => $applied,
        ];
    }

    /**
     * @return Collection<int, int>
     */
    public function connectionIds(User $viewer): Collection
    {
        return Contact::query()
            ->where('user_id', $viewer->id)
            ->whereNotNull('matched_user_id')
            ->distinct()
            ->pluck('matched_user_id')
            ->map(fn ($id) => (int) $id);
    }

    /**
     * @return Collection<int, int>
     */
    public function followedCompanyIds(?User $viewer): Collection
    {
        if ($viewer === null) {
            return collect();
        }

        return JobCompanyFollow::query()
            ->where('user_id', $viewer->id)
            ->pluck('job_company_id')
            ->map(fn ($id) => (int) $id);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function saveSearch(User $viewer, array $filters, ?string $label, bool $notify): JobSavedSearch
    {
        $signature = JobSavedSearch::signatureFor($filters);
        $existing = JobSavedSearch::query()
            ->where('user_id', $viewer->id)
            ->where('signature', $signature)
            ->first();

        if ($existing === null) {
            $count = JobSavedSearch::query()->where('user_id', $viewer->id)->count();

            if ($count >= $this->savedSearchLimit()) {
                throw ValidationException::withMessages([
                    'search' => ['Remove a saved search first — you can keep '.$this->savedSearchLimit().'.'],
                ]);
            }
        }

        $search = $existing ?? new JobSavedSearch([
            'user_id' => $viewer->id,
            'signature' => $signature,
        ]);

        $search->forceFill([
            'filters' => $filters,
            'label' => $label !== null && trim($label) !== '' ? Str::limit(trim($label), 120, '') : $this->guessLabel($filters),
            'notify' => $notify,
        ])->save();

        return $search->refresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function guessLabel(array $filters): ?string
    {
        foreach (['q', 'skill', 'category', 'seniority', 'location'] as $key) {
            if (isset($filters[$key]) && trim((string) $filters[$key]) !== '') {
                return Str::limit(trim((string) $filters[$key]), 120, '');
            }
        }

        return 'All jobs';
    }

    /**
     * Send one digest per notifying search. Returns the number of members told.
     */
    public function notifySavedSearches(): int
    {
        $perSearch = max(1, (int) config('atutu.jobs.discovery.search_notify_limit', 5));
        $sent = 0;

        JobSavedSearch::query()
            ->notifying()
            ->orderBy('id')
            ->chunkById(100, function ($searches) use (&$sent, $perSearch): void {
                foreach ($searches as $search) {
                    $since = $search->last_notified_at ?? Carbon::now()->subWeek();

                    $query = JobPosting::query()
                        ->visible()
                        ->where('created_at', '>', $since)
                        ->where('user_id', '!=', $search->user_id);

                    $matches = $this->filter($query, (array) ($search->filters ?? []), null)
                        ->limit($perSearch)
                        ->get();

                    if ($matches->isEmpty()) {
                        continue;
                    }

                    $first = $matches->first();

                    $this->notifications->notify(
                        $search->user_id,
                        'job.search_match',
                        $matches->count().' '.($matches->count() === 1 ? 'new job' : 'new jobs').' match your search',
                        'Latest: '.$first->title.' at '.$first->company.'.',
                        [
                            'job_posting_id' => $first->id,
                            'job_saved_search_id' => $search->id,
                        ],
                    );

                    $search->forceFill(['last_notified_at' => now()])->save();
                    $sent++;
                }
            });

        return $sent;
    }

    public function newSearchCount(JobSavedSearch $search, ?User $viewer = null): int
    {
        $since = $search->last_seen_at ?? $search->created_at;

        $query = JobPosting::query()
            ->visible()
            ->where('created_at', '>', $since);

        return $this->filter($query, (array) ($search->filters ?? []), $viewer)->count();
    }

    /**
     * Facet counts for the filter sheet.
     *
     * @return array<string, mixed>
     */
    public function facets(?User $viewer): array
    {
        $open = JobPosting::query()->visible();

        $workplaces = (clone $open)
            ->whereNotNull('workplace_type')
            ->selectRaw('workplace_type, COUNT(*) as total')
            ->groupBy('workplace_type')
            ->pluck('total', 'workplace_type');

        $seniority = (clone $open)
            ->whereNotNull('seniority_level')
            ->selectRaw('seniority_level, COUNT(*) as total')
            ->groupBy('seniority_level')
            ->pluck('total', 'seniority_level');

        $companies = (clone $open)
            ->whereNotNull('job_company_id')
            ->selectRaw('job_company_id, COUNT(*) as total')
            ->groupBy('job_company_id')
            ->orderByDesc('total')
            ->limit(10)
            ->with('companyProfile')
            ->get()
            ->filter(fn ($row) => $row->companyProfile !== null)
            ->map(fn ($row): array => [
                'id' => (int) $row->job_company_id,
                'name' => (string) $row->companyProfile->name,
                'slug' => (string) $row->companyProfile->slug,
                'count' => (int) $row->total,
            ])
            ->values()
            ->all();

        $posted = [];

        foreach (JobPosting::POSTED_WINDOWS as $days) {
            $posted[] = [
                'value' => $days,
                'label' => $days === 1 ? 'Past 24 hours' : 'Past '.$days.' days',
                'count' => (clone $open)->where('created_at', '>=', Carbon::now()->subDays($days)->startOfDay())->count(),
            ];
        }

        return [
            'workplace_types' => array_map(
                fn (string $type) => [
                    'value' => $type,
                    'label' => Str::headline($type),
                    'count' => (int) ($workplaces[$type] ?? 0),
                ],
                JobPosting::WORKPLACE_TYPES,
            ),
            'seniority_levels' => array_map(
                fn (string $level) => [
                    'value' => $level,
                    'label' => $this->seniorityLabel($level),
                    'count' => (int) ($seniority[$level] ?? 0),
                ],
                JobPosting::SENIORITY_LEVELS,
            ),
            'posted_windows' => $posted,
            'companies' => $companies,
            'easy_apply_count' => (clone $open)->where('easy_apply', true)->count(),
            'following_count' => $viewer === null ? 0 : JobCompanyFollow::query()->where('user_id', $viewer->id)->count(),
        ];
    }

    public function seniorityLabel(string $level): string
    {
        return match ($level) {
            JobPosting::SENIORITY_INTERNSHIP => 'Internship',
            JobPosting::SENIORITY_ENTRY => 'Entry level',
            JobPosting::SENIORITY_ASSOCIATE => 'Associate',
            JobPosting::SENIORITY_MID_SENIOR => 'Mid-Senior level',
            JobPosting::SENIORITY_DIRECTOR => 'Director',
            JobPosting::SENIORITY_EXECUTIVE => 'Executive',
            default => Str::headline($level),
        };
    }

    private function emptyProof(): array
    {
        return [
            'work_here' => [],
            'work_here_count' => 0,
            'applied_count' => 0,
            'viewed_last_week' => 0,
            'applied_last_day' => 0,
        ];
    }
}
