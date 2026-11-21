<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Http\Resources\HireInvoiceResource;
use App\Modules\HireMe\Http\Resources\HireProfileResource;
use App\Modules\HireMe\Http\Resources\HireRequestResource;
use App\Modules\HireMe\Http\Resources\HireSessionResource;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\HireMe\Services\HireSessionService;
use App\Modules\HireMe\Services\HireSettlementService;
use App\Modules\HireMe\Services\HireTimeline;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HireRequestController extends Controller
{
    use BroadcastsSafely;

    public function index(Request $request, HireMeService $service): JsonResponse
    {
        $profile = $service->requireApprovedProfile($request->user());

        $validated = $request->validate([
            'profession' => ['nullable', Rule::exists('hire_professions', 'code')],
            'urgency' => ['nullable', Rule::in(HireServiceRequest::URGENCIES)],
            'sort' => ['nullable', Rule::in(['distance', 'newest', 'budget'])],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // A read must not persist location; keep the fresher coordinates on the
        // in-memory profile so distance filtering uses them for this response.
        if (isset($validated['latitude'], $validated['longitude'])) {
            $profile->latitude = (float) $validated['latitude'];
            $profile->longitude = (float) $validated['longitude'];
        }

        $request->attributes->set('hire_viewer_profile', $profile);

        $requests = $service->browseRequests($profile, $validated);

        return response()->json([
            'data' => $requests
                ->map(fn (HireServiceRequest $serviceRequest) => (new HireRequestResource($serviceRequest))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listFor($request, 'customer_id');
    }

    public function jobs(Request $request): JsonResponse
    {
        return $this->listFor($request, 'professional_id');
    }

    public function store(Request $request, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'job_type' => ['nullable', Rule::in(HireServiceRequest::JOB_TYPES)],
            'profession' => [
                'required',
                'string',
                'max:50',
                Rule::exists('hire_professions', 'code')->where(
                    fn ($query) => $query->where('is_active', true),
                ),
            ],
            'title' => ['required', 'string', 'max:140'],
            'description' => ['required', 'string', 'max:4000'],
            'budget_type' => ['nullable', Rule::in(HireServiceRequest::BUDGET_TYPES)],
            'budget_min' => ['required', 'integer', 'min:1'],
            'budget_max' => ['nullable', 'integer', 'min:1'],
            'urgency' => ['nullable', Rule::in(HireServiceRequest::URGENCIES)],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'address' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $serviceRequest = $service->createRequest($request->user(), $validated);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ], 201);
    }

    public function show(Request $request, HireServiceRequest $serviceRequest): JsonResponse
    {
        $viewer = $request->user();
        $viewerProfile = HireProfile::query()->where('user_id', $viewer->id)->first();

        $request->attributes->set('hire_viewer_profile', $viewerProfile);

        $relations = [
            'customer',
            'professional',
            'profile.user',
            'team',
            'events',
            'invoice',
            'invoices',
            'review',
            'acceptedOffer',
            'sessions',
            'activeSession',
        ];

        if ($serviceRequest->isOwnedBy($viewer)) {
            $relations['bids'] = fn ($query) => $query
                ->with(['professional', 'profile.user', 'team'])
                ->orderByDesc('amount');
        } elseif ($viewerProfile !== null) {
            $relations['bids'] = fn ($query) => $query
                ->where('professional_id', $viewer->id)
                ->with(['professional', 'profile.user', 'team']);
        }

        if ($serviceRequest->isParticipant($viewer)) {
            $relations['offers'] = fn ($query) => $query
                ->with(['professional', 'profile.user', 'sessions', 'request'])
                ->latest('id');
        }

        $serviceRequest->load($relations)->loadCount('bids');

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ]);
    }

    public function status(Request $request, HireServiceRequest $serviceRequest, HireMeService $service): JsonResponse
    {
        if ($serviceRequest->isPostpaid()) {
            abort(409, 'use_offer_flow');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                HireServiceRequest::STATUS_EN_ROUTE,
                HireServiceRequest::STATUS_ARRIVED,
                HireServiceRequest::STATUS_IN_PROGRESS,
                HireServiceRequest::STATUS_COMPLETED,
                HireServiceRequest::STATUS_CANCELLED,
            ])],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $serviceRequest = $service->transition(
            $request->user(),
            $serviceRequest,
            $validated['status'],
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
            $validated['reason'] ?? null,
        );

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ]);
    }

    public function cancel(Request $request, HireServiceRequest $serviceRequest, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $serviceRequest = $service->cancel($request->user(), $serviceRequest, $validated['reason'] ?? null);

        $serviceRequest->load([
            'customer',
            'professional',
            'profile.user',
            'team',
            'events',
            'invoice',
            'invoices',
            'review',
            'acceptedOffer',
            'sessions',
        ]);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ]);
    }

    public function review(Request $request, HireServiceRequest $serviceRequest, HireMeService $service): JsonResponse
    {
        if ($serviceRequest->isPostpaid()) {
            abort(409, 'use_invoice_review');
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = $service->review($request->user(), $serviceRequest, $validated);

        $serviceRequest = $serviceRequest->refresh()->load([
            'customer',
            'professional',
            'profile.user',
            'team',
            'events',
            'invoice',
            'review',
        ])->loadCount('bids');

        return response()->json([
            'data' => [
                'review' => [
                    'id' => $review->id,
                    'rating' => (int) $review->rating,
                    'comment' => $review->comment,
                    'created_at' => optional($review->created_at)->toIso8601String(),
                ],
                'request' => (new HireRequestResource($serviceRequest))->resolve($request),
            ],
        ], 201);
    }

    public function timeline(Request $request, HireServiceRequest $serviceRequest): JsonResponse
    {
        abort_unless($serviceRequest->isParticipant($request->user()), 403);

        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $serviceRequest->events()->with('actor')->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? 60);
        $events = $query->limit($limit)->get();

        return response()->json([
            'data' => $events
                ->map(fn (HireRequestEvent $event) => [
                    'id' => $event->id,
                    'type' => $event->type,
                    'message' => $event->message,
                    'session_id' => $event->session_id,
                    'latitude' => $event->latitude,
                    'longitude' => $event->longitude,
                    'data' => $event->data,
                    'actor' => $event->actor === null ? null : [
                        'id' => $event->actor->id,
                        'name' => $event->actor->displayName(),
                        'avatar_url' => $event->actor->avatar_url,
                    ],
                    'created_at' => optional($event->created_at)->toIso8601String(),
                ])
                ->values()
                ->all(),
            'meta' => [
                'next_before_id' => $events->count() === $limit ? $events->last()->id : null,
            ],
        ]);
    }

    public function workCompleted(
        Request $request,
        HireServiceRequest $serviceRequest,
        HireSessionService $service,
    ): JsonResponse {
        if ($serviceRequest->job_type !== HireServiceRequest::JOB_TYPE_ONE_OFF) {
            abort(409, 'use_session_endpoint');
        }

        $maxEvidence = max(1, (int) config('atutu.hire_me.max_evidence_items', 6));

        $validated = $request->validate([
            'hours_worked' => ['nullable', 'numeric', 'min:0.25', 'max:24'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'array', 'max:'.$maxEvidence],
            'evidence.*' => ['string', 'max:2048'],
        ]);

        $session = $this->singleSession($serviceRequest);
        $session = $service->complete($request->user(), $session, $validated);

        return $this->sessionActionResponse($request, $session);
    }

    public function approveOneOff(
        Request $request,
        HireServiceRequest $serviceRequest,
        HireSessionService $service,
    ): JsonResponse {
        if ($serviceRequest->job_type !== HireServiceRequest::JOB_TYPE_ONE_OFF) {
            abort(409, 'use_session_endpoint');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $this->singleSession($serviceRequest);
        $result = $service->approve($request->user(), $session, $validated);

        $serviceRequest = $result['session']->request?->refresh();
        $serviceRequest?->load(['customer', 'professional', 'profile.user', 'invoices', 'sessions', 'review']);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => [
                'session' => (new HireSessionResource(
                    $result['session']->load(['invoices', 'request']),
                ))->resolve($request),
                'invoice' => $result['invoice'] === null
                    ? null
                    : (new HireInvoiceResource(
                        $result['invoice']->load(['sessions', 'serviceRequest']),
                    ))->resolve($request),
                'milestone' => $result['milestone'],
                'request' => $serviceRequest === null
                    ? null
                    : (new HireRequestResource($serviceRequest))->resolve($request),
            ],
        ], $result['invoice'] === null ? 200 : 201);
    }

    public function dispute(
        Request $request,
        HireServiceRequest $serviceRequest,
        HireSettlementService $settlement,
        HireTimeline $timeline,
    ): JsonResponse {
        abort_unless($serviceRequest->isParticipant($request->user()), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'evidence' => ['nullable', 'array', 'max:6'],
            'evidence.*' => ['string', 'max:2048'],
        ]);

        $invoice = $serviceRequest->invoices()
            ->whereNotIn('status', [
                HireInvoice::STATUS_PAID,
                HireInvoice::STATUS_VOID,
            ])
            ->latest('id')
            ->first();

        if ($invoice !== null) {
            $settlement->dispute($request->user(), $invoice, $validated);
        } else {
            if ($serviceRequest->isTerminal()) {
                abort(409, 'request_terminal');
            }

            $serviceRequest->forceFill([
                'status' => HireServiceRequest::STATUS_DISPUTED,
                'last_activity_at' => now(),
            ])->save();

            $timeline->record(
                $serviceRequest,
                $request->user(),
                HireRequestEvent::TYPE_INVOICE_DISPUTED,
                'Request disputed: '.$validated['reason'],
                ['reason' => $validated['reason'], 'evidence' => $validated['evidence'] ?? []],
            );

            $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'request.disputed'));
        }

        $serviceRequest = $serviceRequest->refresh()->load([
            'customer',
            'professional',
            'profile.user',
            'team',
            'invoice',
            'invoices',
            'review',
            'sessions',
            'acceptedOffer',
        ]);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        return response()->json([
            'data' => (new HireRequestResource($serviceRequest))->resolve($request),
        ]);
    }

    private function singleSession(HireServiceRequest $serviceRequest): HireJobSession
    {
        $session = $serviceRequest->sessions()->orderBy('sequence')->first();

        abort_if($session === null, 409, 'no_session');

        return $session;
    }

    private function sessionActionResponse(Request $request, HireJobSession $session): JsonResponse
    {
        $session->load(['invoices', 'request']);

        $serviceRequest = $session->request?->refresh();
        $serviceRequest?->load(['customer', 'professional', 'profile.user', 'invoices', 'sessions', 'review']);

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

    private function listFor(Request $request, string $column): JsonResponse
    {
        $validated = $request->validate([
            'state' => ['nullable', Rule::in(['active', 'open', 'completed', 'cancelled', 'all'])],
            'profession' => ['nullable', Rule::exists('hire_professions', 'code')],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = HireServiceRequest::query()
            ->where($column, $request->user()->id)
            ->with([
                'customer',
                'professional',
                'profile.user',
                'team',
                'invoice',
                'invoices',
                'review',
                'acceptedOffer',
                'sessions',
                'activeSession',
            ])
            ->withCount('bids');

        $state = $validated['state'] ?? 'active';

        match ($state) {
            'active' => $query->whereIn('status', [
                HireServiceRequest::STATUS_OPEN,
                HireServiceRequest::STATUS_ASSIGNED,
                HireServiceRequest::STATUS_EN_ROUTE,
                HireServiceRequest::STATUS_ARRIVED,
                HireServiceRequest::STATUS_IN_PROGRESS,
                HireServiceRequest::STATUS_WORK_COMPLETED,
                HireServiceRequest::STATUS_AWAITING_PAYMENT,
                HireServiceRequest::STATUS_PAYMENT_PENDING,
                HireServiceRequest::STATUS_DISPUTED,
            ]),
            'open' => $query->where('status', HireServiceRequest::STATUS_OPEN),
            'completed' => $query->where('status', HireServiceRequest::STATUS_COMPLETED),
            'cancelled' => $query->whereIn('status', [
                HireServiceRequest::STATUS_CANCELLED,
                HireServiceRequest::STATUS_EXPIRED,
            ]),
            default => null,
        };

        if (isset($validated['profession'])) {
            $query->where('profession', $validated['profession']);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? config('atutu.hire_me.list_limit', 40));

        $items = $query->latest('id')->limit($limit)->get();

        $viewerProfile = HireProfile::query()->where('user_id', $request->user()->id)->first();
        $request->attributes->set('hire_viewer_profile', $viewerProfile);

        return response()->json([
            'data' => $items
                ->map(fn (HireServiceRequest $serviceRequest) => (new HireRequestResource($serviceRequest))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'state' => $state,
                'next_before_id' => $items->count() === $limit ? $items->last()->id : null,
                'viewer_profile' => $viewerProfile === null
                    ? null
                    : (new HireProfileResource($viewerProfile))->resolve($request),
            ],
        ]);
    }
}
