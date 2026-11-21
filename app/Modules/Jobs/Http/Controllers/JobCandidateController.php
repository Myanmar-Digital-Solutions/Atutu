<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobCandidateProfileResource;
use App\Modules\Jobs\Models\JobCandidateEducation;
use App\Modules\Jobs\Models\JobCandidateExperience;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobRecentView;
use App\Modules\Jobs\Services\CandidateProfileService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class JobCandidateController extends Controller
{
    public function mine(Request $request, CandidateProfileService $service): JsonResponse
    {
        $profile = $service->forUser($request->user());
        $profile->load(['experiences.companyProfile', 'educations']);

        return response()->json([
            'data' => $profile->exists
                ? (new JobCandidateProfileResource($profile))->resolve($request)
                : null,
            'meta' => $this->meta($service),
            'activity' => $this->activity($request->user()),
        ]);
    }

    public function update(Request $request, CandidateProfileService $service): JsonResponse
    {
        $validated = $request->validate([
            'headline' => ['nullable', 'string', 'max:140'],
            'location' => ['nullable', 'string', 'max:120'],
            'about' => ['nullable', 'string', 'max:4000'],
            'skills' => ['nullable', 'array', 'max:20'],
            'skills.*' => ['string', 'max:40'],
            'links' => ['nullable', 'array', 'max:5'],
            'links.*.label' => ['nullable', 'string', 'max:40'],
            'links.*.url' => ['required', 'string', 'max:500'],
            'open_to_work' => ['nullable', 'boolean'],
            'is_discoverable' => ['nullable', 'boolean'],
            'open_to_categories' => ['nullable', 'array', 'max:10'],
            'open_to_categories.*' => [Rule::in(JobPosting::CATEGORIES)],
            'open_to_types' => ['nullable', 'array', 'max:10'],
            'open_to_types.*' => [Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'open_to_workplaces' => ['nullable', 'array', 'max:3'],
            'open_to_workplaces.*' => [Rule::in(JobPosting::WORKPLACE_TYPES)],
            'salary_expectation_min' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'salary_expectation_max' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);

        $viewer = $request->user();
        $profile = $service->forUser($viewer);

        if (! $profile->exists) {
            $profile->save();
        }

        $profile = $service->update($profile, $validated);
        $profile->load(['user', 'experiences.companyProfile', 'educations']);

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ]);
    }

    public function storeResume(Request $request, CandidateProfileService $service): JsonResponse
    {
        $request->validate([
            'resume' => [
                'required',
                'file',
                'mimes:'.implode(',', $service->resumeExtensions()),
                'max:'.max(1, $service->resumes()->maxKb()),
            ],
        ]);

        $viewer = $request->user();
        $profile = $service->forUser($viewer);

        if (! $profile->exists) {
            $profile->save();
        }

        $profile = $service->storeResume($profile, $request->file('resume'));
        $profile->load(['user', 'experiences.companyProfile', 'educations']);

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ]);
    }

    public function destroyResume(Request $request, CandidateProfileService $service): JsonResponse
    {
        $profile = $service->forUser($request->user());

        if ($profile->exists) {
            $service->clearResume($profile);
        }

        return response()->json([
            'data' => ['resume' => null],
        ]);
    }

    public function downloadResume(Request $request, CandidateProfileService $service): JsonResponse
    {
        $profile = JobCandidateProfile::query()->where('user_id', $request->user()->id)->first();

        abort_unless($profile !== null && $profile->hasResume(), 404);

        $url = $service->resumes()->url($profile->resume_path);

        abort_if($url === null, 404);

        return response()->json([
            'data' => [
                'name' => $profile->resume_name,
                'url' => $url,
            ],
        ]);
    }

    public function addExperience(Request $request, CandidateProfileService $service): JsonResponse
    {
        $validated = $this->experienceRules($request);

        $profile = $this->profile($request, $service);
        $experience = $service->addExperience($profile, $validated);
        $experience->load('companyProfile');
        $profile->load(['user', 'experiences.companyProfile', 'educations']);

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ], 201);
    }

    public function updateExperience(
        Request $request,
        JobCandidateExperience $experience,
        CandidateProfileService $service,
    ): JsonResponse {
        $this->assertOwnExperience($request, $experience);

        $validated = $this->experienceRules($request);
        $service->updateExperience($experience, $validated);

        $profile = $experience->profile()->with(['user', 'experiences.companyProfile', 'educations'])->firstOrFail();

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ]);
    }

    public function destroyExperience(
        Request $request,
        JobCandidateExperience $experience,
    ): JsonResponse {
        $this->assertOwnExperience($request, $experience);

        $experience->delete();

        return response()->json([
            'data' => ['deleted' => true],
        ]);
    }

    public function addEducation(Request $request, CandidateProfileService $service): JsonResponse
    {
        $validated = $this->educationRules($request);

        $profile = $this->profile($request, $service);
        $service->addEducation($profile, $validated);
        $profile->load(['user', 'experiences.companyProfile', 'educations']);

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ], 201);
    }

    public function updateEducation(
        Request $request,
        JobCandidateEducation $education,
        CandidateProfileService $service,
    ): JsonResponse {
        $this->assertOwnEducation($request, $education);

        $service->updateEducation($education, $this->educationRules($request));

        $profile = $education->profile()->with(['user', 'experiences.companyProfile', 'educations'])->firstOrFail();

        return response()->json([
            'data' => (new JobCandidateProfileResource($profile))->resolve($request),
        ]);
    }

    public function destroyEducation(
        Request $request,
        JobCandidateEducation $education,
    ): JsonResponse {
        $this->assertOwnEducation($request, $education);

        $education->delete();

        return response()->json([
            'data' => ['deleted' => true],
        ]);
    }

    /**
     * A member's public profile card, visible to the owner and to recruiters
     * only when the member opted into "open to work".
     */
    public function show(
        Request $request,
        User $member,
        CandidateProfileService $service,
    ): JsonResponse {
        $viewer = $request->user();
        $profile = JobCandidateProfile::query()
            ->where('user_id', $member->id)
            ->with(['user', 'experiences.companyProfile', 'educations'])
            ->first();

        abort_if($profile === null || ! $service->visibleTo($profile, $viewer), 404);

        $payload = (new JobCandidateProfileResource($profile))->resolve($request);
        unset($payload['resume']);

        return response()->json([
            'data' => $payload,
        ]);
    }

    /**
     * Recruiter-side talent search. Only employers with at least one posting
     * may browse members, and resumes are never part of this payload.
     */
    public function talent(Request $request, CandidateProfileService $service): JsonResponse
    {
        $viewer = $request->user();

        abort_unless(
            JobPosting::query()->where('user_id', $viewer->id)->exists(),
            403,
            'Publish a job posting to browse candidates.',
        );

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'skill' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(JobPosting::CATEGORIES)],
            'type' => ['nullable', Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'workplace' => ['nullable', Rule::in(JobPosting::WORKPLACE_TYPES)],
            'has_resume' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = $service->talentQuery($validated);

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $profiles = $query->limit($limit + 1)->get();

        return response()->json([
            'data' => $profiles
                ->take($limit)
                ->map(function (JobCandidateProfile $profile) use ($request): array {
                    $payload = (new JobCandidateProfileResource($profile))->resolve($request);
                    unset($payload['resume']);

                    return $payload;
                })
                ->values()
                ->all(),
            'has_more' => $profiles->count() > $limit,
        ]);
    }

    private function profile(Request $request, CandidateProfileService $service): JobCandidateProfile
    {
        $profile = $service->forUser($request->user());

        if (! $profile->exists) {
            $profile->save();
        }

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(CandidateProfileService $service): array
    {
        return [
            'categories' => array_map(
                fn (string $category) => ['value' => $category, 'label' => Str::headline($category)],
                JobPosting::CATEGORIES,
            ),
            'employment_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => Str::headline($type)],
                JobPosting::EMPLOYMENT_TYPES,
            ),
            'workplace_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => Str::headline($type)],
                JobPosting::WORKPLACE_TYPES,
            ),
            'resume_extensions' => $service->resumeExtensions(),
            'resume_max_kb' => $service->resumes()->maxKb(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function activity(User $viewer): array
    {
        return [
            'viewed_jobs' => JobRecentView::query()->where('user_id', $viewer->id)->count(),
            'recent_views' => JobRecentView::query()
                ->where('user_id', $viewer->id)
                ->where('viewed_at', '>=', now()->subWeek())
                ->count(),
        ];
    }

    /**
     * Presence is enforced by the service so partial updates and creates share
     * one rule set.
     *
     * @return array<string, mixed>
     */
    private function experienceRules(Request $request): array
    {
        return $request->validate([
            'title' => ['sometimes', 'string', 'max:140'],
            'company' => ['sometimes', 'string', 'max:160'],
            'location' => ['nullable', 'string', 'max:120'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['nullable', 'date'],
            'is_current' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:4000'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function educationRules(Request $request): array
    {
        return $request->validate([
            'school' => ['sometimes', 'string', 'max:160'],
            'degree' => ['nullable', 'string', 'max:120'],
            'field' => ['nullable', 'string', 'max:120'],
            'start_year' => ['nullable', 'integer', 'min:1950', 'max:'.((int) now()->format('Y') + 10)],
            'end_year' => ['nullable', 'integer', 'min:1950', 'max:'.((int) now()->format('Y') + 10)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function assertOwnExperience(Request $request, JobCandidateExperience $experience): void
    {
        abort_unless($experience->profile?->user_id === $request->user()->id, 403);
    }

    private function assertOwnEducation(Request $request, JobCandidateEducation $education): void
    {
        abort_unless($education->profile?->user_id === $request->user()->id, 403);
    }
}
