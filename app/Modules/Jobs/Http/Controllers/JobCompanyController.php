<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobCompanyResource;
use App\Modules\Jobs\Http\Resources\JobPostingResource;
use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Models\JobCompanyFollow;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\JobCompanyService;
use App\Modules\Jobs\Services\JobDiscoveryService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JobCompanyController extends Controller
{
    public function index(Request $request, JobCompanyService $service, JobDiscoveryService $discovery): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'industry' => ['nullable', 'string', 'max:60'],
            'size' => ['nullable', Rule::in(JobCompany::SIZES)],
            'following' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['name', 'jobs', 'followers'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $viewer = $request->user();
        $limit = (int) ($validated['limit'] ?? $service->listLimit());

        $query = JobCompany::query()
            ->active()
            ->with('business.vendors')
            ->withCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()])
            ->withCount('follows')
            ->withExists([
                'follows as is_following' => fn (Builder $query) => $query->where('user_id', $viewer->id),
            ]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('name', 'like', $term)
                    ->orWhere('tagline', 'like', $term)
                    ->orWhere('industry', 'like', $term)
                    ->orWhere('headquarters', 'like', $term)
                    ->orWhere('specialties', 'like', $term);
            });
        }

        if (isset($validated['industry'])) {
            $query->where('industry', $validated['industry']);
        }

        if (isset($validated['size'])) {
            $query->where('company_size', $validated['size']);
        }

        if (array_key_exists('following', $validated) && filter_var($validated['following'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('id', $discovery->followedCompanyIds($viewer));
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        match ($validated['sort'] ?? 'jobs') {
            'name' => $query->orderBy('name'),
            'followers' => $query->orderByDesc('follows_count')->orderBy('name'),
            default => $query->orderByDesc('open_postings_count')->orderByDesc('follows_count')->orderBy('name'),
        };

        $companies = $query->orderByDesc('id')->limit($limit + 1)->get();

        return response()->json([
            'data' => $companies
                ->take($limit)
                ->map(fn (JobCompany $company) => (new JobCompanyResource($company))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $companies->count() > $limit,
            'industries' => JobCompany::query()
                ->active()
                ->whereNotNull('industry')
                ->where('industry', '!=', '')
                ->selectRaw('industry, COUNT(*) as total')
                ->groupBy('industry')
                ->orderByDesc('total')
                ->limit(20)
                ->get()
                ->map(fn ($row): array => ['value' => (string) $row->industry, 'count' => (int) $row->total])
                ->values()
                ->all(),
        ]);
    }

    public function mine(Request $request, JobCompanyService $service): JsonResponse
    {
        $viewer = $request->user();

        $companies = JobCompany::query()
            ->where(function (Builder $query) use ($viewer): void {
                $query->where('created_by', $viewer->id)
                    ->orWhereHas('business.vendors', fn (Builder $inner) => $inner->where('user_id', $viewer->id));
            })
            ->with(['business.vendors'])
            ->withCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()])
            ->withCount('follows')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $companies
                ->map(fn (JobCompany $company) => (new JobCompanyResource($company))->resolve($request))
                ->values()
                ->all(),
            'followed' => $service->followedBy($viewer)
                ->map(fn (JobCompany $company) => (new JobCompanyResource($company))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function show(
        Request $request,
        JobCompany $company,
        JobCompanyService $service,
        JobDiscoveryService $discovery,
    ): JsonResponse {
        $viewer = $request->user();

        abort_unless($company->is_active || $company->manages($viewer), 404);

        $company->load(['business.vendors', 'creator']);
        $company->loadCount(['postings as open_postings_count' => fn (Builder $query) => $query->visible()]);
        $company->setAttribute('followers_count', $service->followersCount($company));
        $company->setAttribute('is_following', $company->isFollowedBy($viewer));

        $postings = $service->postingsQuery($company)
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications')
            ->latest('id')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => (new JobCompanyResource($company))->resolve($request),
            'postings' => $postings
                ->map(fn (JobPosting $posting) => (new JobPostingResource($posting))->resolve($request))
                ->values()
                ->all(),
            'locations' => $service->locations($company),
            'similar' => $service->similar($company)
                ->map(fn (JobCompany $other) => (new JobCompanyResource($other))->resolve($request))
                ->values()
                ->all(),
            'proof' => $discovery->companyProof($company, $viewer),
        ]);
    }

    public function postings(
        Request $request,
        JobCompany $company,
        JobCompanyService $service,
        JobDiscoveryService $discovery,
    ): JsonResponse {
        $validated = $request->validate([
            'location' => ['nullable', 'string', 'max:120'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $viewer = $request->user();
        $limit = (int) ($validated['limit'] ?? 20);

        $query = $service->postingsQuery($company)
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications');

        $discovery->decorate($query, $viewer);
        $discovery->filter($query, array_intersect_key($validated, array_flip(['location', 'before_id'])), $viewer);
        $discovery->sort($query, 'newest', null);

        $postings = $query->limit($limit + 1)->get();

        return response()->json([
            'data' => $postings
                ->take($limit)
                ->map(fn (JobPosting $posting) => (new JobPostingResource($posting))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $postings->count() > $limit,
        ]);
    }

    public function follow(Request $request, JobCompany $company, JobCompanyService $service): JsonResponse
    {
        $count = $service->follow($company, $request->user(), $request->has('notify') ? $request->boolean('notify') : true);

        return response()->json([
            'data' => ['following' => true, 'followers_count' => $count],
        ]);
    }

    public function unfollow(Request $request, JobCompany $company, JobCompanyService $service): JsonResponse
    {
        $count = $service->unfollow($company, $request->user());

        return response()->json([
            'data' => ['following' => false, 'followers_count' => $count],
        ]);
    }

    public function update(Request $request, JobCompany $company, JobCompanyService $service): JsonResponse
    {
        $service->assertManages($company, $request->user());

        $validated = $request->validate([
            'tagline' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:8000'],
            'industry' => ['nullable', 'string', 'max:60'],
            'company_size' => ['nullable', Rule::in(JobCompany::SIZES)],
            'headquarters' => ['nullable', 'string', 'max:120'],
            'founded_year' => ['nullable', 'integer', 'min:1800', 'max:'.(int) now()->format('Y')],
            'website_url' => ['nullable', 'string', 'max:500'],
            'specialties' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.jobs.companies.max_specialties', 8))],
            'specialties.*' => ['string', 'max:60'],
        ]);

        $company = $service->update($company, $validated);

        $company->load('business.vendors');

        return response()->json([
            'data' => (new JobCompanyResource($company))->resolve($request),
        ]);
    }

    public function storeMedia(Request $request, JobCompany $company, JobCompanyService $service): JsonResponse
    {
        $service->assertManages($company, $request->user());

        $kind = $request->input('kind') === 'cover' ? 'cover' : 'logo';

        $validated = $request->validate([
            'image' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                $kind === 'cover' ? 'max:4096' : 'max:2048',
            ],
        ]);

        $company = $service->storeMedia($company, $validated['image'], $kind);
        $company->load('business.vendors');

        return response()->json([
            'data' => (new JobCompanyResource($company))->resolve($request),
        ]);
    }

    public function followers(Request $request, JobCompany $company): JsonResponse
    {
        abort_unless($company->manages($request->user()), 403);

        $followers = JobCompanyFollow::query()
            ->where('job_company_id', $company->id)
            ->with('user')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (JobCompanyFollow $follow): array => [
                'id' => $follow->user?->id,
                'name' => $follow->user?->displayName(),
                'username' => $follow->user?->username,
                'avatar_url' => $follow->user?->avatar_url,
                'notify' => (bool) $follow->notify,
                'followed_at' => optional($follow->created_at)->toIso8601String(),
            ])
            ->filter(fn (array $row) => $row['id'] !== null)
            ->values()
            ->all();

        return response()->json([
            'data' => $followers,
            'total' => JobCompanyFollow::query()->where('job_company_id', $company->id)->count(),
        ]);
    }
}
