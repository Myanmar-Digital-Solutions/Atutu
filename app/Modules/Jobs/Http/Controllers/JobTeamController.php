<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobShareResource;
use App\Modules\Jobs\Http\Resources\JobTeamEarningResource;
use App\Modules\Jobs\Http\Resources\JobTeamResource;
use App\Modules\Jobs\Http\Resources\JobTeamReviewResource;
use App\Modules\Jobs\Models\JobShare;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamReview;
use App\Modules\Jobs\Services\JobTeamService;
use App\Modules\Jobs\Services\TeamEconomyService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JobTeamController extends Controller
{
    public function index(Request $request, JobTeamService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'profession' => ['nullable', 'string', 'max:60'],
            'city' => ['nullable', 'string', 'max:80'],
            'skill' => ['nullable', 'string', 'max:40'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'verified' => ['nullable', 'boolean'],
            'available' => ['nullable', 'boolean'],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'sort' => ['nullable', 'in:rating,newest,reviews,earnings'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $result = $service->search($validated, $request->user());

        return response()->json([
            'data' => $result['teams']
                ->map(fn (JobTeam $team) => (new JobTeamResource($team))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'total' => $result['total'],
                'next_before_id' => $result['next_before_id'],
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $teams = JobTeam::query()
            ->whereHas('activeMembers', fn (Builder $query) => $query->where('user_id', $viewer->id))
            ->with('owner')
            ->withCount(['activeMembers as members_count'])
            ->withExists(['activeMembers as is_member' => fn (Builder $query) => $query->where('user_id', $viewer->id)])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $teams
                ->map(fn (JobTeam $team) => (new JobTeamResource($team))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, JobTeamService $service): JsonResponse
    {
        $validated = $this->validateTeam($request);
        $team = $service->create($request->user(), $validated);
        $team->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ], 201);
    }

    public function show(Request $request, JobTeam $team): JsonResponse
    {
        $viewer = $request->user();
        $isMember = $team->hasActiveMember($viewer);

        if (! $isMember) {
            if (! $team->is_active || $team->isSuspended()) {
                abort(404);
            }
        }

        $team->load(['owner', 'activeMembers.user'])
            ->loadCount(['activeMembers as members_count'])
            ->load([
                'shares' => fn ($query) => $query
                    ->with(['job', 'user', 'team'])
                    ->orderByDesc('id')
                    ->limit(20),
            ]);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ]);
    }

    public function showBySlug(Request $request, string $slug, JobTeamService $service): JsonResponse
    {
        $team = $service->findPublic($slug);

        if ($team === null) {
            abort(404);
        }

        $team->load(['owner', 'activeMembers.user']);
        $team->load(['reviews' => fn ($query) => $query
            ->where('status', JobTeamReview::STATUS_PUBLISHED)
            ->with(['author', 'job'])
            ->orderByDesc('id')
            ->limit(10)]);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
            'meta' => [
                'reviews' => JobTeamReviewResource::collection($team->reviews)
                    ->resolve($request),
            ],
        ]);
    }

    public function update(Request $request, JobTeam $team, JobTeamService $service): JsonResponse
    {
        $validated = $this->validateTeam($request, true);
        $team = $service->update($request->user(), $team, $validated);
        $team->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ]);
    }

    public function updateMember(
        Request $request,
        JobTeam $team,
        User $user,
        JobTeamService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'skills' => ['sometimes', 'array', 'max:20'],
            'skills.*' => ['string', 'max:40'],
            'availability' => ['sometimes', 'array', 'max:7'],
            'availability.*.day' => ['required_with:availability', 'in:'.implode(',', JobTeamService::DAYS)],
            'availability.*.from' => ['required_with:availability', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'availability.*.to' => ['required_with:availability', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'hourly_rate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'is_public' => ['sometimes', 'boolean'],
            'payout_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);

        $member = $service->updateMember($request->user(), $team, $user, $validated);

        return response()->json([
            'data' => [
                'user_id' => $member->user_id,
                'role' => $member->role,
                'title' => $member->title,
                'skills' => $member->skills ?? [],
                'availability' => $member->availability ?? [],
                'hourly_rate' => $member->hourly_rate,
                'payout_bps' => (int) $member->payout_bps,
                'is_public' => (bool) $member->is_public,
                'name' => $member->user?->displayName(),
            ],
        ]);
    }

    public function join(Request $request, JobTeamService $service): JsonResponse
    {
        $validated = $request->validate([
            'invite_code' => ['required', 'string', 'max:12'],
        ]);

        $team = $service->join($request->user(), $validated['invite_code']);
        $team->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ]);
    }

    public function leave(Request $request, JobTeam $team, JobTeamService $service): JsonResponse
    {
        $team = $service->leave($request->user(), $team);
        $team->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ]);
    }

    public function removeMember(
        Request $request,
        JobTeam $team,
        User $user,
        JobTeamService $service,
    ): JsonResponse {
        $team = $service->remove($request->user(), $team, $user);
        $team->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => (new JobTeamResource($team))->resolve($request),
        ]);
    }

    public function shares(Request $request, JobTeam $team): JsonResponse
    {
        abort_unless($team->hasActiveMember($request->user()), 403);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $shares = JobShare::query()
            ->where('team_id', $team->id)
            ->with(['job', 'user', 'team'])
            ->when(
                isset($validated['before_id']),
                fn (Builder $query) => $query->where('id', '<', $validated['before_id']),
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

    public function dashboard(Request $request, JobTeam $team, TeamEconomyService $economy): JsonResponse
    {
        $summary = $economy->dashboard($team, $request->user());

        $team->load(['owner', 'activeMembers.user'])
            ->loadCount(['activeMembers as members_count']);

        return response()->json([
            'data' => [
                'team' => (new JobTeamResource($team))->resolve($request),
                'summary' => $summary,
            ],
        ]);
    }

    public function earnings(Request $request, JobTeam $team, TeamEconomyService $economy): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $earnings = $economy->earnings($request->user(), $team, (int) ($validated['limit'] ?? 50));

        return response()->json([
            'data' => JobTeamEarningResource::collection($earnings)->resolve($request),
        ]);
    }

    public function myEarnings(Request $request, TeamEconomyService $economy): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $earnings = $economy->earnings($request->user(), null, (int) ($validated['limit'] ?? 50));

        return response()->json([
            'data' => JobTeamEarningResource::collection($earnings)->resolve($request),
        ]);
    }

    public function reviews(Request $request, JobTeam $team): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $reviews = JobTeamReview::query()
            ->where('team_id', $team->id)
            ->where('status', JobTeamReview::STATUS_PUBLISHED)
            ->with(['author', 'job'])
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', $validated['before_id']))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => JobTeamReviewResource::collection($reviews)->resolve($request),
            'meta' => [
                'next_before_id' => $reviews->count() === $limit ? $reviews->last()?->id : null,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTeam(Request $request, bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$presence, 'string', 'max:80'],
            'profession' => [$presence, 'string', 'max:60'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'about' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'skills' => ['sometimes', 'array', 'max:20'],
            'skills.*' => ['string', 'max:40'],
            'languages' => ['sometimes', 'array', 'max:10'],
            'languages.*' => ['string', 'max:40'],
            'service_area' => ['sometimes', 'nullable', 'string', 'max:160'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'availability' => ['sometimes', 'array', 'max:7'],
            'availability.*.day' => ['required_with:availability', 'in:'.implode(',', JobTeamService::DAYS)],
            'availability.*.from' => ['required_with:availability', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'availability.*.to' => ['required_with:availability', 'regex:/^([01]\d|2[0-3]):([0-5]\d)$/'],
            'min_rate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'max_rate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'avatar_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'cover_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'visibility' => ['sometimes', 'in:public,unlisted'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
