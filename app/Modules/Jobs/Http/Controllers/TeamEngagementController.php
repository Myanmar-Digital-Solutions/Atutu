<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Jobs\Http\Resources\JobTeamEngagementResource;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Jobs\Services\TeamEconomyService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamEngagementController extends Controller
{
    public function index(Request $request, JobTeam $team): JsonResponse
    {
        abort_unless($team->hasActiveMember($request->user()), 403);

        $validated = $request->validate([
            'status' => ['nullable', 'in:applied,accepted,in_progress,completed,declined,withdrawn,cancelled'],
            'kind' => ['nullable', 'in:job,hire'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $engagements = JobTeamEngagement::query()
            ->where('team_id', $team->id)
            ->with(['team', 'job', 'hireRequest', 'lead', 'applicant'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['kind']), fn (Builder $query) => $query->where('kind', $validated['kind']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', $validated['before_id']))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => JobTeamEngagementResource::collection($engagements)->resolve($request),
            'meta' => [
                'next_before_id' => $engagements->count() === $limit ? $engagements->last()?->id : null,
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $engagements = JobTeamEngagement::query()
            ->where(function (Builder $query) use ($viewer): void {
                $query->where('lead_user_id', $viewer->id)
                    ->orWhere('applied_by', $viewer->id)
                    ->orWhereHas('team.activeMembers', fn (Builder $query) => $query->where('user_id', $viewer->id));
            })
            ->with(['team', 'job', 'hireRequest', 'lead', 'applicant'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => JobTeamEngagementResource::collection($engagements)->resolve($request),
        ]);
    }

    public function show(Request $request, JobTeamEngagement $engagement): JsonResponse
    {
        $viewer = $request->user();
        $team = $engagement->team;

        $allowed = $team !== null && $team->hasActiveMember($viewer);

        if (! $allowed && $engagement->lead_user_id === $viewer->id) {
            $allowed = true;
        }

        if (! $allowed && $engagement->applied_by === $viewer->id) {
            $allowed = true;
        }

        if (! $allowed && $engagement->kind === JobTeamEngagement::KIND_JOB && $engagement->job?->isOwnedBy($viewer)) {
            $allowed = true;
        }

        if (! $allowed && $engagement->kind === JobTeamEngagement::KIND_HIRE && $engagement->hireRequest?->isOwnedBy($viewer)) {
            $allowed = true;
        }

        abort_unless($allowed, 403);

        $engagement->load(['team', 'job', 'hireRequest', 'lead', 'applicant', 'earnings']);

        return response()->json([
            'data' => (new JobTeamEngagementResource($engagement))->resolve($request),
        ]);
    }

    public function apply(
        Request $request,
        JobTeam $team,
        JobPosting $job,
        TeamEconomyService $economy,
    ): JsonResponse {
        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'cover_letter' => ['nullable', 'string', 'max:5000'],
            'proposed_amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'certificate_ids' => ['nullable', 'array', 'max:12'],
            'certificate_ids.*' => ['integer', 'min:1'],
        ]);

        $engagement = $economy->applyToJob($request->user(), $team, $job, $validated);

        return response()->json([
            'data' => (new JobTeamEngagementResource($engagement))->resolve($request),
        ], 201);
    }

    public function bid(
        Request $request,
        JobTeam $team,
        HireServiceRequest $serviceRequest,
        HireMeService $hireMe,
        TeamEconomyService $economy,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'eta_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'message' => ['nullable', 'string', 'max:1000'],
            'source' => ['nullable', 'in:request_feed,chat,crew'],
        ]);

        [$bid, $engagement] = DB::transaction(function () use ($request, $team, $serviceRequest, $hireMe, $economy, $validated): array {
            /** @var HireBid $bid */
            $bid = $hireMe->placeBid($request->user(), $serviceRequest, $validated);

            $engagement = $economy->attachBid(
                $request->user(),
                $bid,
                $team,
                (int) $validated['amount'],
            );

            return [$bid, $engagement];
        });

        return response()->json([
            'data' => [
                'bid' => [
                    'id' => $bid->id,
                    'amount' => (int) $bid->amount,
                    'currency' => $bid->currency,
                    'status' => $bid->status,
                    'team_id' => $team->id,
                ],
                'engagement' => (new JobTeamEngagementResource(
                    $engagement->refresh()->load(['team', 'hireRequest', 'lead', 'applicant']),
                ))->resolve($request),
            ],
        ], 201);
    }

    public function withdraw(
        Request $request,
        JobTeamEngagement $engagement,
        TeamEconomyService $economy,
    ): JsonResponse {
        $engagement = $economy->withdraw($request->user(), $engagement);

        return response()->json([
            'data' => (new JobTeamEngagementResource($engagement))->resolve($request),
        ]);
    }

    public function review(
        Request $request,
        JobTeamEngagement $engagement,
        TeamEconomyService $economy,
    ): JsonResponse {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'work_quality' => ['nullable', 'integer', 'min:1', 'max:5'],
            'timeliness' => ['nullable', 'integer', 'min:1', 'max:5'],
            'communication' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = $economy->review($request->user(), $engagement, $validated);

        return response()->json([
            'data' => (new \App\Modules\Jobs\Http\Resources\JobTeamReviewResource($review))->resolve($request),
        ], 201);
    }
}
