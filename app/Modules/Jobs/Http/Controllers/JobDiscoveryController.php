<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Http\Resources\JobPostingResource;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobSavedSearch;
use App\Modules\Jobs\Services\JobDiscoveryService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JobDiscoveryController extends Controller
{
    public function recommended(Request $request, JobDiscoveryService $service): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $viewer = $request->user();
        $items = $service->recommended($viewer, isset($validated['limit']) ? (int) $validated['limit'] : null);

        return response()->json([
            'data' => array_map(function (array $item) use ($request, $service): array {
                $posting = $item['posting'];
                $posting->setAttribute('social_proof', $service->socialProof($posting, $request->user()));

                return array_merge(
                    (new JobPostingResource($posting))->resolve($request),
                    [
                        'match_score' => $item['score'],
                        'match_reason' => $item['reason'],
                    ],
                );
            }, $items),
        ]);
    }

    public function searches(Request $request, JobDiscoveryService $service): JsonResponse
    {
        $viewer = $request->user();

        $searches = JobSavedSearch::query()
            ->where('user_id', $viewer->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $searches
                ->map(function (JobSavedSearch $search) use ($service, $viewer): array {
                    $search->setAttribute('new_count', $service->newSearchCount($search, $viewer));

                    return $this->payload($search);
                })
                ->values()
                ->all(),
            'limit' => $service->savedSearchLimit(),
        ]);
    }

    public function storeSearch(Request $request, JobDiscoveryService $service): JsonResponse
    {
        $validated = $request->validate(
            JobSavedSearch::filterRules()
                + ['label' => ['nullable', 'string', 'max:120'], 'notify' => ['nullable', 'boolean']],
        );

        $search = $service->saveSearch(
            $request->user(),
            JobSavedSearch::onlyFilters($validated),
            $validated['label'] ?? null,
            $request->has('notify') ? $request->boolean('notify') : true,
        );

        return response()->json([
            'data' => $this->payload($search),
        ], 201);
    }

    public function updateSearch(
        Request $request,
        JobSavedSearch $search,
        JobDiscoveryService $service,
    ): JsonResponse {
        abort_unless($search->user_id === $request->user()->id, 404);

        $search->forceFill([
            'notify' => $request->boolean('notify'),
            'label' => trim((string) $request->input('label')) !== ''
                ? mb_substr(trim((string) $request->input('label')), 0, 120)
                : $search->label,
        ])->save();

        return response()->json([
            'data' => $this->payload($search->refresh()),
        ]);
    }

    public function destroySearch(Request $request, JobSavedSearch $search): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);

        $search->delete();

        return response()->json([
            'data' => ['deleted' => true],
        ]);
    }

    public function seen(Request $request, JobSavedSearch $search, JobDiscoveryService $service): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);

        $search->forceFill(['last_seen_at' => now()])->save();
        $search->setAttribute('new_count', 0);

        return response()->json([
            'data' => $this->payload($search),
        ]);
    }

    public function results(Request $request, JobSavedSearch $search, JobDiscoveryService $service): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);

        $viewer = $request->user();
        $limit = (int) $request->input('limit', config('atutu.jobs.list_limit', 30));
        $limit = min(max(1, $limit), 100);

        $query = JobPosting::query()
            ->visible()
            ->with(['employer', 'business', 'companyProfile'])
            ->withCount('applications');

        $service->decorate($query, $viewer);
        $service->filter($query, (array) ($search->filters ?? []), $viewer);
        $query->orderByRaw(
            'CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until >= ?) THEN 1 ELSE 0 END DESC',
            [now()],
        );
        $service->sort($query, 'newest', null);

        $postings = $query->limit($limit)->get();

        $search->forceFill(['last_seen_at' => now()])->save();

        return response()->json([
            'data' => $postings
                ->map(fn (JobPosting $posting) => (new JobPostingResource($posting))->resolve($request))
                ->values()
                ->all(),
            'search' => $this->payload($search->refresh()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(JobSavedSearch $search): array
    {
        return [
            'id' => $search->id,
            'label' => $search->label,
            'filters' => (object) ($search->filters ?? []),
            'notify' => (bool) $search->notify,
            'new_count' => (int) ($search->getAttribute('new_count') ?? 0),
            'last_seen_at' => optional($search->last_seen_at)->toIso8601String(),
            'last_notified_at' => optional($search->last_notified_at)->toIso8601String(),
            'created_at' => optional($search->created_at)->toIso8601String(),
        ];
    }
}
