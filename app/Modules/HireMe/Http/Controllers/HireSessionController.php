<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Http\Resources\HireInvoiceResource;
use App\Modules\HireMe\Http\Resources\HireRequestResource;
use App\Modules\HireMe\Http\Resources\HireSessionResource;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireSessionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HireSessionController extends Controller
{
    public function index(Request $request, HireServiceRequest $serviceRequest): JsonResponse
    {
        abort_unless($serviceRequest->isParticipant($request->user()), 403);

        $sessions = $serviceRequest->sessions()
            ->with(['invoices', 'request'])
            ->get();

        return response()->json([
            'data' => $sessions
                ->map(fn (HireJobSession $session) => (new HireSessionResource($session))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'job_type' => $serviceRequest->job_type,
                'payment_timing' => $serviceRequest->payment_timing,
                'sessions_total' => (int) $serviceRequest->sessions_total,
                'sessions_settled' => (int) $serviceRequest->sessions_settled,
                'active_session_id' => $serviceRequest->active_session_id,
            ],
        ]);
    }

    public function start(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $session = $service->start(
            $request->user(),
            $session,
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
        );

        return $this->sessionResponse($request, $session);
    }

    public function complete(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $maxEvidence = max(1, (int) config('atutu.hire_me.max_evidence_items', 6));

        $validated = $request->validate([
            'hours_worked' => ['nullable', 'numeric', 'min:0.25', 'max:24'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'array', 'max:'.$maxEvidence],
            'evidence.*' => ['string', 'max:2048'],
        ]);

        $session = $service->complete($request->user(), $session, $validated);

        return $this->sessionResponse($request, $session);
    }

    public function approve(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $service->approve($request->user(), $session, $validated);
        $serviceRequest = $result['session']->request?->refresh();

        if ($serviceRequest !== null) {
            $serviceRequest->load(['customer', 'professional', 'profile.user', 'invoice', 'invoices', 'sessions', 'review']);
        }

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => [
                'session' => (new HireSessionResource($result['session']->load(['invoices', 'request'])))->resolve($request),
                'invoice' => $result['invoice'] === null
                    ? null
                    : (new HireInvoiceResource($result['invoice']->load(['sessions', 'serviceRequest'])))->resolve($request),
                'milestone' => $result['milestone'],
                'request' => $serviceRequest === null
                    ? null
                    : (new HireRequestResource($serviceRequest))->resolve($request),
            ],
        ], $result['invoice'] === null ? 200 : 201);
    }

    public function rework(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $session = $service->rework($request->user(), $session, $validated['reason']);

        return $this->sessionResponse($request, $session);
    }

    public function cancel(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $session = $service->cancel($request->user(), $session, $validated['reason'] ?? null);

        return $this->sessionResponse($request, $session);
    }

    public function reschedule(Request $request, HireJobSession $session, HireSessionService $service): JsonResponse
    {
        $validated = $request->validate([
            'scheduled_start_at' => ['required', 'date', 'after:now'],
            'scheduled_end_at' => ['nullable', 'date', 'after:scheduled_start_at'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $session = $service->reschedule($request->user(), $session, $validated);

        return $this->sessionResponse($request, $session);
    }

    private function sessionResponse(Request $request, HireJobSession $session): JsonResponse
    {
        $session->load(['invoices', 'request']);

        $serviceRequest = $session->request?->refresh();

        if ($serviceRequest !== null) {
            $serviceRequest->load(['customer', 'professional', 'profile.user', 'invoice', 'invoices', 'sessions', 'review']);
        }

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => [
                'session' => (new HireSessionResource($session))->resolve($request),
                'request' => $serviceRequest === null
                    ? null
                    : (new HireRequestResource($serviceRequest))->resolve($request),
            ],
        ]);
    }
}
