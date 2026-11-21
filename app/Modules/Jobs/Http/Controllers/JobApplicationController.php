<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobApplicationResource;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\CandidateProfileService;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Jobs\Services\JobReferralService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class JobApplicationController extends Controller
{
    public function store(
        Request $request,
        JobPosting $job,
        JobBoardService $service,
        JobReferralService $referrals,
        CandidateProfileService $profiles,
    ): JsonResponse {
        $validated = $request->validate([
            'cover_letter' => ['nullable', 'string', 'max:4000'],
            'certificate_ids' => ['nullable', 'array', 'max:12'],
            'certificate_ids.*' => ['integer', 'min:1'],
            'share_token' => ['nullable', 'string', 'max:40'],
            'answers' => ['nullable', 'array', 'max:'.max(1, (int) config('atutu.jobs.easy_apply.max_questions', 8))],
            'answers.*.question_id' => ['required', 'integer', 'min:1'],
            'answers.*.value' => ['nullable', 'max:500'],
        ]);

        $answers = $this->stringifyAnswers($validated['answers'] ?? []);

        abort_unless($job->isOpen(), 404);

        $viewer = $request->user();

        $share = $referrals->claim(
            $job,
            $viewer,
            $validated['share_token'] ?? null,
        );

        $profile = $job->acceptsProfileApplications()
            ? $profiles->forUser($viewer)
            : null;

        $extras = [
            'via' => $job->acceptsProfileApplications() ? JobApplication::VIA_PROFILE : JobApplication::VIA_MANUAL,
            'answers' => $answers,
            'snapshot' => $profile === null ? null : $profiles->snapshot($profile),
            'resume_path' => $profile?->resume_path,
            'resume_name' => $profile?->resume_name,
        ];

        $application = $service->apply(
            $viewer,
            $job,
            $validated['cover_letter'] ?? null,
            $validated['certificate_ids'] ?? null,
            $share,
            $extras,
        );

        if ($share !== null) {
            $referrals->recordApplication($share, $application);
        }

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
        ], 201);
    }

    public function mine(Request $request, JobBoardService $service): JsonResponse
    {
        $applications = JobApplication::query()
            ->with($service->applicationRelations())
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $applications
                ->map(fn (JobApplication $application) => (new JobApplicationResource($application))->resolve($request))
                ->all(),
        ]);
    }

    public function received(Request $request, JobBoardService $service): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(JobApplication::STATUSES)],
            'job_id' => ['nullable', 'integer', 'min:1'],
            'unread' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $viewer = $request->user();
        $limit = (int) ($validated['limit'] ?? config('atutu.jobs.list_limit', 30));

        $base = JobApplication::query()
            ->whereHas('job', fn ($query) => $query->where('user_id', $viewer->id));

        if (isset($validated['job_id'])) {
            $base->where('job_posting_id', (int) $validated['job_id']);
        }

        if (isset($validated['status'])) {
            $base->where('status', $validated['status']);
        }

        if (array_key_exists('unread', $validated)) {
            filter_var($validated['unread'], FILTER_VALIDATE_BOOLEAN)
                ? $base->whereNull('employer_viewed_at')
                : $base->whereNotNull('employer_viewed_at');
        }

        $statusCounts = (clone $base)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $newCount = (clone $base)->whereNull('employer_viewed_at')->count();

        $query = (clone $base)
            ->with($service->applicationRelations())
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $applications = $query->limit($limit + 1)->get();
        $hasMore = $applications->count() > $limit;

        return response()->json([
            'data' => $applications
                ->take($limit)
                ->map(fn (JobApplication $application) => (new JobApplicationResource($application))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'status_counts' => $statusCounts,
            'new_count' => $newCount,
            'total' => (clone $base)->count(),
        ]);
    }

    public function index(Request $request, JobPosting $job, JobBoardService $service): JsonResponse
    {
        abort_unless($job->isOwnedBy($request->user()), 403);

        $status = (string) $request->query('status', 'all');

        if (! in_array($status, JobApplication::STATUSES, true)) {
            $status = 'all';
        }

        $applications = JobApplication::query()
            ->with($service->applicationRelations())
            ->where('job_posting_id', $job->id)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $applications
                ->map(fn (JobApplication $application) => (new JobApplicationResource($application))->resolve($request))
                ->all(),
            'job' => [
                'id' => $job->id,
                'title' => $job->title,
                'applications_count' => $applications->count(),
                'is_open' => $job->isOpen(),
            ],
            'status_counts' => $job->applications()
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
        ]);
    }

    public function show(Request $request, JobApplication $application, JobBoardService $service): JsonResponse
    {
        $viewer = $request->user();
        $isApplicant = $application->user_id === $viewer->id;
        $isEmployer = $application->job !== null && $application->job->isOwnedBy($viewer);

        abort_unless($isApplicant || $isEmployer, 403);

        if ($isEmployer && $application->employer_viewed_at === null) {
            $application->forceFill(['employer_viewed_at' => now()])->save();
        }

        $application->load([...$service->applicationRelations(), 'events.actor']);

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
        ]);
    }

    public function update(
        Request $request,
        JobApplication $application,
        JobBoardService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(JobApplication::STATUSES)],
            'employer_notes' => ['nullable', 'string', 'max:4000'],
            'interview_at' => ['nullable', 'date'],
            'interview_mode' => ['nullable', Rule::in(JobApplication::INTERVIEW_MODES)],
            'interview_location' => ['nullable', 'string', 'max:160'],
            'interview_notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $detailKeys = ['employer_notes', 'interview_at', 'interview_mode', 'interview_location', 'interview_notes'];
        $hasDetails = Arr::hasAny($validated, $detailKeys);
        $hasStatus = array_key_exists('status', $validated) && $validated['status'] !== null;

        if (! $hasDetails && ! $hasStatus) {
            throw ValidationException::withMessages([
                'application' => ['Provide a status, a note or interview details.'],
            ]);
        }

        if ($hasStatus) {
            $application = $service->updateApplicationStatus(
                $request->user(),
                $application,
                $validated['status'],
            );
        }

        if ($hasDetails) {
            $application = $service->updateApplicationDetails(
                $request->user(),
                $application,
                Arr::only($validated, $detailKeys),
            );
        }

        if ($application->job !== null
            && $application->job->isOwnedBy($request->user())
            && $application->employer_viewed_at === null) {
            $application->forceFill(['employer_viewed_at' => now()])->save();
        }

        $application->load([...$service->applicationRelations(), 'events.actor']);

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
        ]);
    }

    public function withdraw(
        Request $request,
        JobApplication $application,
        JobBoardService $service,
    ): JsonResponse {
        $application = $service->withdraw($request->user(), $application);
        $application->load([...$service->applicationRelations(), 'events.actor']);

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
        ]);
    }

    /**
     * A yes/no answer may arrive as a JSON boolean; the screening service only
     * stores text, so canonicalise it here instead of rejecting the request.
     *
     * @param  array<int, mixed>  $answers
     * @return array<int, array<string, mixed>>
     */
    private function stringifyAnswers(array $answers): array
    {
        $clean = [];

        foreach ($answers as $index => $answer) {
            if (! is_array($answer)) {
                continue;
            }

            $value = $answer['value'] ?? null;

            if (is_bool($value)) {
                $answer['value'] = $value ? 'yes' : 'no';
            } elseif (is_array($value)) {
                throw ValidationException::withMessages([
                    'answers.'.$index.'.value' => ['Answer with text, not a list.'],
                ]);
            }

            $clean[] = $answer;
        }

        return $clean;
    }
}
