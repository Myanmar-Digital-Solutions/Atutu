<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Http\Resources\HireBidResource;
use App\Modules\HireMe\Http\Resources\HireRequestResource;
use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HireBidController extends Controller
{
    public function applications(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([
                HireBid::STATUS_PENDING,
                HireBid::STATUS_ACCEPTED,
                HireBid::STATUS_REJECTED,
                HireBid::STATUS_WITHDRAWN,
            ])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = HireBid::query()
            ->where('professional_id', $request->user()->id)
            ->with(['serviceRequest.customer', 'professional', 'profile.user', 'conversation', 'team'])
            ->latest('id');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? config('atutu.hire_me.list_limit', 40));
        $bids = $query->limit($limit)->get();

        return response()->json([
            'data' => $bids
                ->map(fn (HireBid $bid) => (new HireBidResource($bid))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $bids->count() === $limit ? $bids->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, HireServiceRequest $serviceRequest, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'eta_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $bid = $service->placeBid($request->user(), $serviceRequest, $validated);
        $bid->load(['professional', 'profile.user', 'team', 'conversation']);

        return response()->json([
            'data' => (new HireBidResource($bid))->resolve($request),
            'meta' => [
                'conversation_id' => $bid->conversation_id,
                'conversation' => $bid->conversation === null ? null : [
                    'id' => $bid->conversation->id,
                    'type' => $bid->conversation->type,
                ],
                'service_request_id' => $bid->service_request_id,
                'request' => [
                    'id' => $serviceRequest->id,
                    'bids_count' => $serviceRequest->bids()->count(),
                ],
            ],
        ], 201);
    }

    public function forRequest(Request $request, HireServiceRequest $serviceRequest): JsonResponse
    {
        abort_unless($serviceRequest->isOwnedBy($request->user()), 403);

        $bids = $serviceRequest->bids()
            ->with(['professional', 'profile.user', 'team', 'conversation'])
            ->orderByDesc('amount')
            ->get();

        return response()->json([
            'data' => $bids
                ->map(fn (HireBid $bid) => (new HireBidResource($bid))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'count' => $bids->count(),
                'pending' => $bids->where('status', HireBid::STATUS_PENDING)->count(),
            ],
        ]);
    }

    public function destroy(Request $request, HireBid $bid, HireMeService $service): JsonResponse
    {
        $bid = $service->withdrawBid($request->user(), $bid);

        return response()->json([
            'data' => (new HireBidResource($bid->load(['professional', 'profile.user', 'team'])))->resolve($request),
        ]);
    }

    public function accept(Request $request, HireBid $bid, HireMeService $service): JsonResponse
    {
        $serviceRequest = $bid->serviceRequest;

        abort_if($serviceRequest === null, 404);

        $serviceRequest = $service->acceptBid($request->user(), $serviceRequest, $bid);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ]);
    }
}
