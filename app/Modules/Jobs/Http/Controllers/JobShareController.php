<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobShareResource;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Services\JobReferralService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JobShareController extends Controller
{
    public function store(
        Request $request,
        JobPosting $job,
        JobReferralService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'team_id' => ['nullable', 'integer', 'min:1', 'exists:job_teams,id'],
            'channel' => ['nullable', Rule::in(JobShare::CHANNELS)],
            'note' => ['nullable', 'string', 'max:280'],
        ]);

        $share = $service->share($request->user(), $job, $validated);
        $share->load(['job', 'user', 'team']);

        return response()->json([
            'data' => (new JobShareResource($share))->resolve($request),
        ], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $shares = JobShare::query()
            ->where('user_id', $request->user()->id)
            ->with(['job', 'team', 'rewards'])
            ->when(
                isset($validated['before_id']),
                fn ($query) => $query->where('id', '<', $validated['before_id']),
            )
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $shares
                ->map(fn (JobShare $share) => (new JobShareResource($share))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $shares->count() === $limit ? $shares->last()?->id : null,
            ],
        ]);
    }

    public function show(string $token, Request $request, JobReferralService $service): JsonResponse
    {
        $share = JobShare::query()->where('uuid', $token)->first();

        if ($share === null || $share->job === null) {
            abort(404);
        }

        $share = $service->recordClick($share);
        $share->load(['job.employer', 'job.business', 'user', 'team']);

        return response()->json([
            'data' => (new JobShareResource($share))->resolve($request),
        ]);
    }
}
