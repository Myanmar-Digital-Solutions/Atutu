<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Http\Resources\LocationShareResource;
use App\Modules\Chat\Http\Resources\MessageResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Services\LocationShareService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LocationShareController extends Controller
{
    public function indexForConversation(
        Request $request,
        Conversation $conversation,
        LocationShareService $locations,
    ): JsonResponse {
        Gate::authorize('view', $conversation);

        $me = $request->user();

        return response()->json([
            'data' => $locations->visibleInConversation($me, $conversation)
                ->map(fn (LocationShare $share) => $this->sharePayload($request, $share, $me))
                ->values()
                ->all(),
        ]);
    }

    public function storeForConversation(
        Request $request,
        Conversation $conversation,
        LocationShareService $locations,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('send', $conversation);

        $validated = $request->validate($this->startRules(withReply: true));
        $me = $request->user();

        [$share, $message] = $locations->start($me, $validated, $conversation);

        $audit->log('location.share_started', $me, $share, [
            'conversation_id' => $conversation->id,
            'is_live' => $share->isLive(),
        ]);

        return response()->json([
            'message' => $message === null ? null : (new MessageResource($message))->resolve($request),
            'share' => $this->sharePayload($request, $share, $me),
        ], $share->wasRecentlyCreated ? 201 : 200);
    }

    public function store(
        Request $request,
        LocationShareService $locations,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate($this->startRules(withReply: false));
        $me = $request->user();
        $conversation = null;

        if (isset($validated['conversation_id'])) {
            $conversation = Conversation::query()->findOrFail((int) $validated['conversation_id']);
            Gate::authorize('send', $conversation);
        }

        [$share, $message] = $locations->start($me, $validated, $conversation);

        $audit->log('location.share_started', $me, $share, [
            'conversation_id' => $conversation?->id,
            'source_type' => $share->source_type,
            'is_live' => $share->isLive(),
        ]);

        return response()->json([
            'message' => $message === null ? null : (new MessageResource($message))->resolve($request),
            'share' => $this->sharePayload($request, $share, $me),
        ], $share->wasRecentlyCreated ? 201 : 200);
    }

    public function show(
        Request $request,
        LocationShare $share,
        LocationShareService $locations,
    ): JsonResponse {
        $me = $request->user();

        if (! $locations->canView($me, $share)) {
            abort(403, 'You are not allowed to see this location.');
        }

        $share->loadMissing(['user', 'latestUpdate']);

        $resource = (new LocationShareResource($share))
            ->withCoordinates()
            ->withTrail()
            ->withPermission(true, $locations->canManage($me, $share))
            ->resolve($request);

        return response()->json($resource);
    }

    public function index(Request $request, LocationShareService $locations): JsonResponse
    {
        $me = $request->user();

        return response()->json([
            'data' => $locations->visibleFor($me)
                ->map(fn (LocationShare $share) => $this->sharePayload($request, $share, $me))
                ->values()
                ->all(),
        ]);
    }

    public function update(
        Request $request,
        LocationShare $share,
        LocationShareService $locations,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'between:0,10000'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'speed_kph' => ['nullable', 'numeric', 'between:0,1000'],
        ]);

        $me = $request->user();
        $share = $locations->push($me, $share, $validated);

        $audit->log('location.share_updated', $me, $share, [
            'conversation_id' => $share->conversation_id,
            'update_id' => $share->latestUpdate?->id,
        ]);

        return response()->json($this->sharePayload($request, $share, $me));
    }

    public function stop(
        Request $request,
        LocationShare $share,
        LocationShareService $locations,
        AuditLogger $audit,
    ): JsonResponse {
        $me = $request->user();
        $share = $locations->stop($me, $share);

        $audit->log('location.share_stopped', $me, $share, [
            'conversation_id' => $share->conversation_id,
        ]);

        return response()->json($this->sharePayload($request, $share, $me));
    }

    private function sharePayload(Request $request, LocationShare $share, User $viewer): array
    {
        $share->loadMissing('user');

        return (new LocationShareResource($share))
            ->withCoordinates()
            ->withPermission(true, $viewer->id === $share->user_id)
            ->resolve($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function startRules(bool $withReply): array
    {
        $maxDuration = max(1, (int) config('atutu.locations.max_duration_minutes', 1440));
        $maxAudience = max(1, (int) config('atutu.locations.max_audience', 50));

        $rules = [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'label' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'accuracy_m' => ['nullable', 'numeric', 'between:0,10000'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'speed_kph' => ['nullable', 'numeric', 'between:0,1000'],
            'is_live' => ['nullable', 'boolean'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:'.$maxDuration],
            'audience' => ['nullable', Rule::in([
                LocationShare::AUDIENCE_CONVERSATION,
                LocationShare::AUDIENCE_SELECTED,
            ])],
            'visible_to' => ['nullable', 'array', 'max:'.$maxAudience],
            'visible_to.*' => ['integer', 'distinct', Rule::exists('users', 'id')],
            'client_id' => ['nullable', 'string', 'max:64'],
            'source_type' => ['nullable', 'string', 'max:60', 'required_with:source_id'],
            'source_id' => ['nullable', 'integer', 'min:1', 'required_with:source_type'],
        ];

        if ($withReply) {
            $rules['reply_to_id'] = ['nullable', 'integer', 'min:1'];
        } else {
            $rules['conversation_id'] = ['nullable', 'integer', 'exists:conversations,id'];
        }

        return $rules;
    }
}
