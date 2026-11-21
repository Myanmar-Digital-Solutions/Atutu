<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\HireMe\Http\Resources\HireOfferResource;
use App\Modules\HireMe\Http\Resources\HireRequestResource;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireOfferService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HireOfferController extends Controller
{
    public function index(Request $request, HireServiceRequest $serviceRequest): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($serviceRequest->isParticipant($viewer), 403);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(HireOffer::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $serviceRequest->offers()
            ->with(['professional', 'profile.user', 'sessions', 'request']);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $offers = $query
            ->limit((int) ($validated['limit'] ?? 40))
            ->get();

        return response()->json([
            'data' => $offers
                ->map(fn (HireOffer $offer) => (new HireOfferResource($offer))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, HireServiceRequest $serviceRequest, HireOfferService $service): JsonResponse
    {
        $validated = $request->validate([
            'professional_id' => ['nullable', 'integer', 'exists:users,id'],
            'job_type' => ['nullable', Rule::in(HireServiceRequest::JOB_TYPES)],
            'price' => ['required', 'integer', 'min:1'],
            'sessions_count' => ['nullable', 'integer', 'min:1', 'max:52'],
            'session_duration_minutes' => ['nullable', 'integer', 'min:15', 'max:720'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0.25', 'max:24'],
            'max_hours' => ['nullable', 'numeric', 'min:0.25', 'max:24'],
            'recurrence' => ['nullable', 'array'],
            'scheduled_start_at' => ['required', 'date'],
            'scheduled_end_at' => ['nullable', 'date', 'after:scheduled_start_at'],
            'settlement_plan' => ['nullable', Rule::in(HireOffer::SETTLEMENT_PLANS)],
            'milestone_size' => ['nullable', 'integer', 'min:1', 'max:52'],
            'cancellation_hours' => ['nullable', 'integer', 'min:0', 'max:168'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:5', 'max:10080'],
            'conversation_id' => ['nullable', 'integer', 'exists:conversations,id'],
        ]);

        $result = $service->create($request->user(), $serviceRequest, $validated);
        $offer = $result['offer']->load(['professional', 'profile.user', 'sessions', 'request']);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => [
                'offer' => (new HireOfferResource($offer))->resolve($request),
                'message' => (new MessageResource($result['message']->loadMissing('sender')))->resolve($request),
                'superseded_offer_id' => $result['superseded_offer_id'],
            ],
        ], 201);
    }

    public function accept(Request $request, HireOffer $offer, HireOfferService $service): JsonResponse
    {
        $offer = $service->accept($request->user(), $offer);

        $offer->load(['professional', 'profile.user', 'sessions', 'request']);

        $serviceRequest = $offer->request;

        if ($serviceRequest !== null) {
            $serviceRequest->load([
                'customer',
                'professional',
                'profile.user',
                'acceptedOffer',
                'sessions',
                'offers',
                'invoice',
                'review',
            ]);

            $request->attributes->set(
                'hire_viewer_profile',
                HireProfile::query()->where('user_id', $request->user()->id)->first(),
            );
        }

        return response()->json([
            'data' => [
                'offer' => (new HireOfferResource($offer))->resolve($request),
                'request' => $serviceRequest === null
                    ? null
                    : (new HireRequestResource($serviceRequest))->resolve($request),
            ],
        ]);
    }

    public function reject(Request $request, HireOffer $offer, HireOfferService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $offer = $service->reject($request->user(), $offer, $validated['reason'] ?? null);

        return response()->json([
            'data' => (new HireOfferResource($offer->load(['professional', 'profile.user', 'request'])))->resolve($request),
        ]);
    }

    public function withdraw(Request $request, HireOffer $offer, HireOfferService $service): JsonResponse
    {
        $offer = $service->withdraw($request->user(), $offer);

        return response()->json([
            'data' => (new HireOfferResource($offer->load(['professional', 'profile.user', 'request'])))->resolve($request),
        ]);
    }
}
