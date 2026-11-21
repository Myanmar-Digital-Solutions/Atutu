<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Http\Resources\PointBidPredictionResource;
use App\Modules\PointBid\Http\Resources\PointBidPredictionStakeResource;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPredictionStake;
use App\Modules\PointBid\Services\PredictionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class PointBidPredictionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(PointBidPrediction::STATUSES)],
            'mine' => ['nullable', Rule::in(['created', 'staked'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = PointBidPrediction::query()
            ->with(['options', 'listing'])
            ->withCount('stakes')
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                ($validated['mine'] ?? null) === 'created',
                fn (Builder $query) => $query->where('created_by', $viewer->id),
            )
            ->when(
                ($validated['mine'] ?? null) === 'staked',
                fn (Builder $query) => $query->whereHas('stakes', fn (Builder $stake) => $stake->where('user_id', $viewer->id)),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        $this->attachMyStakes($viewer->id, collect($paginator->items()));

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PointBidPrediction $prediction) => (new PointBidPredictionResource($prediction))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function show(Request $request, PointBidPrediction $prediction): JsonResponse
    {
        $prediction->load(['options', 'listing'])->loadCount('stakes');
        $this->attachMyStakes($request->user()->id, collect([$prediction]));

        return response()->json([
            'data' => (new PointBidPredictionResource($prediction))->resolve($request),
        ]);
    }

    public function store(
        Request $request,
        MarketplaceListing $listing,
        PredictionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'type' => ['required', Rule::in($service->allowedTypes())],
            'question' => ['nullable', 'string', 'max:180'],
            'closes_at' => ['nullable', 'date'],
            'threshold' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'options' => ['nullable', 'array', 'min:2', 'max:'.max(2, (int) config('atutu.pointbid.max_range_options', 6))],
            'options.*.min' => ['required_with:options', 'integer', 'min:0'],
            'options.*.max' => ['required_with:options', 'integer', 'min:0'],
            'options.*.label' => ['nullable', 'string', 'max:80'],
            'yes_label' => ['nullable', 'string', 'max:80'],
            'no_label' => ['nullable', 'string', 'max:80'],
        ]);

        $prediction = $service->create($request->user(), $listing, $validated);

        $prediction->setAttribute('my_stake', null);
        $prediction->setAttribute('stakes_count', 0);

        return response()->json([
            'data' => (new PointBidPredictionResource($prediction))->resolve($request),
        ], 201);
    }

    public function stake(
        Request $request,
        PointBidPrediction $prediction,
        PredictionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'option_id' => ['required', 'integer', 'min:1'],
            'points' => ['required', 'integer', 'min:1'],
        ]);

        $stake = $service->stake(
            $request->user(),
            $prediction,
            (int) $validated['option_id'],
            (int) $validated['points'],
        );

        return response()->json([
            'data' => (new PointBidPredictionStakeResource($stake))->resolve($request),
        ], 201);
    }

    public function close(
        Request $request,
        PointBidPrediction $prediction,
        PredictionService $service,
    ): JsonResponse {
        $prediction = $service->close($request->user(), $prediction);
        $prediction->loadCount('stakes');
        $this->attachMyStakes($request->user()->id, collect([$prediction]));

        return response()->json([
            'data' => (new PointBidPredictionResource($prediction))->resolve($request),
        ]);
    }

    /**
     * @param  Collection<int, PointBidPrediction>  $predictions
     */
    private function attachMyStakes(int $userId, Collection $predictions): void
    {
        $stakes = PointBidPredictionStake::query()
            ->with('option')
            ->where('user_id', $userId)
            ->whereIn('pointbid_prediction_id', $predictions->pluck('id'))
            ->get()
            ->keyBy('pointbid_prediction_id');

        foreach ($predictions as $prediction) {
            $prediction->setAttribute('my_stake', $stakes->get($prediction->id));
        }
    }
}
