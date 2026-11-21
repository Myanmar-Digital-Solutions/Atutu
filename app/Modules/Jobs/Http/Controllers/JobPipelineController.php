<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobApplicationResource;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\SavedJob;
use App\Modules\Jobs\Services\JobBoardService;
use App\Modules\Jobs\Services\JobPipelineService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class JobPipelineController extends Controller
{
    public function board(
        Request $request,
        JobPosting $job,
        JobPipelineService $service,
    ): JsonResponse {
        abort_unless($job->isOwnedBy($request->user()), 403);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(JobApplication::STATUSES, ['all']))],
        ]);

        return response()->json([
            'data' => $service->board($job, $validated),
            'job' => [
                'id' => $job->id,
                'title' => $job->title,
                'company' => $job->company,
                'is_open' => $job->isOpen(),
                'easy_apply' => (bool) $job->easy_apply,
            ],
            'stages' => array_map(
                fn (string $stage): array => [
                    'value' => $stage,
                    'label' => $service->stageLabel($stage),
                    'next' => $service->nextStages($stage),
                ],
                JobApplication::STATUSES,
            ),
        ]);
    }

    public function move(
        Request $request,
        JobApplication $application,
        JobPipelineService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'stage' => ['required', Rule::in(JobApplication::STATUSES)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $application = $service->move(
            $request->user(),
            $application,
            $validated['stage'],
            $validated['note'] ?? null,
        );

        $application->load(['events.actor', 'answers']);

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
            'next_stages' => $service->nextStages((string) $application->status),
        ]);
    }

    public function annotate(
        Request $request,
        JobApplication $application,
        JobPipelineService $service,
        JobBoardService $board,
    ): JsonResponse {
        $maxTags = max(1, (int) config('atutu.jobs.pipeline.max_tags', 10));

        $validated = $request->validate([
            'tags' => ['nullable', 'array', 'max:'.$maxTags],
            'tags.*' => ['string', 'max:40'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);

        if (! array_key_exists('tags', $validated) && ! array_key_exists('rating', $validated)) {
            throw ValidationException::withMessages([
                'tags' => ['Add a tag or a rating.'],
            ]);
        }

        $application = $service->annotate($request->user(), $application, $validated);
        $application->load(['events.actor', 'answers', ...$board->applicationRelations()]);

        return response()->json([
            'data' => (new JobApplicationResource($application))->resolve($request),
        ]);
    }

    public function connect(
        Request $request,
        JobApplication $application,
        JobPipelineService $service,
        JobBoardService $board,
    ): JsonResponse {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:'.max(10, (int) config('atutu.jobs.pipeline.message_note_max', 1000))],
        ]);

        $application->load(['job.employer', 'user']);

        $result = $service->connect($request->user(), $application, $request, $validated['note'] ?? null);

        $application->load($board->applicationRelations());

        return response()->json([
            'data' => $result['conversation'],
            'created' => $result['created'],
            'application' => (new JobApplicationResource($application))->resolve($request),
        ], $result['created'] ? 201 : 200);
    }

    public function insights(
        Request $request,
        JobPosting $job,
        JobPipelineService $service,
    ): JsonResponse {
        abort_unless($job->isOwnedBy($request->user()), 403);

        return response()->json([
            'data' => $service->insights($job),
            'saved_count' => SavedJob::query()->where('job_posting_id', $job->id)->count(),
        ]);
    }
}
