<?php

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Events\CallAnswered;
use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Events\CallParticipantUpdated;
use App\Modules\Calls\Events\CallSignal;
use App\Modules\Calls\Events\CallStarted;
use App\Modules\Calls\Http\Requests\SignalCallRequest;
use App\Modules\Calls\Http\Resources\CallResource;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Services\CallExpiry;
use App\Modules\Calls\Support\CallPath;
use App\Modules\Calls\Support\TurnCredentials;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CallController extends Controller
{
    use BroadcastsSafely;

    /**
     * @var list<string>
     */
    private const RELATIONS = ['caller', 'callee', 'conversation', 'participants'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user();

        $calls = Call::query()
            ->where(function ($query) use ($me) {
                $query->where('caller_id', $me->id)
                    ->orWhere('callee_id', $me->id)
                    ->orWhereHas('participants', fn ($participants) => $participants
                        ->where('users.id', $me->id));
            })
            ->with(self::RELATIONS)
            ->latest('id')
            ->limit(100)
            ->get();

        return CallResource::collection($calls);
    }

    /**
     * The relay credential for this member's own peer connections.
     *
     * A static TURN password is good forever, so it never belongs in a distributed app
     * bundle; when the realm secret is configured this hands back a pair that expires and
     * the client re-reads it before a long call runs out.
     */
    public function iceCredentials(Request $request): JsonResponse
    {
        $relays = app(TurnCredentials::class);
        $relay = $relays->relay($request->user()->id);

        if ($relay === null) {
            return response()->json([
                'message' => 'No call relay is configured on this platform.',
                'code' => 'relay_unavailable',
            ], 503);
        }

        return response()->json([
            'ice_servers' => $relays->iceServers($request->user()->id),
            'ice_transport_policy' => $relays->transportPolicy(),
            'expires_at' => $relay['expires_at'] ?? null,
            'ttl' => isset($relay['expires_at']) ? max(1, $relay['expires_at'] - time()) : null,
        ]);
    }

    public function store(
        Request $request,
        Conversation $conversation,
        UserPrivacyService $privacy,
    ): JsonResponse {
        Gate::authorize('view', $conversation);

        $me = $request->user();

        if (! config('atutu.calls.enabled', true)) {
            return response()->json(['message' => 'Calls are currently disabled.'], 403);
        }

        $validated = $request->validate([
            'media' => ['nullable', 'string', 'in:audio,video'],
            'network_type' => ['nullable', 'string', Rule::in([...CallPath::IFACES, 'unknown'])],
        ]);

        $media = $validated['media'] ?? Call::MEDIA_AUDIO;

        if ($media === Call::MEDIA_VIDEO && ! config('atutu.calls.video_enabled', true)) {
            return response()->json([
                'message' => 'Video calls are currently disabled.',
                'code' => 'video_disabled',
            ], 403);
        }

        $this->expireStaleCalls();

        if ($conversation->isGroup()) {
            return $this->storeGroupCall($request, $conversation, $me, $media, $privacy);
        }

        if ($conversation->type !== 'direct') {
            return response()->json(
                ['message' => 'Calls are only available for direct and group chats.'],
                422,
            );
        }

        $peerId = $conversation->participants()
            ->pluck('users.id')
            ->first(fn (int $id) => $id !== $me->id);

        if ($peerId === null) {
            return response()->json(['message' => 'This conversation has no other participant.'], 422);
        }

        $peer = User::find($peerId);

        if ($peer === null || $peer->isDeactivated() || ! $privacy->canCall($me, $peer)) {
            return response()->json(['message' => 'You cannot call this person.'], 403);
        }

        return DB::transaction(function () use ($request, $conversation, $me, $peerId, $media) {
            $this->lockUsers([$me->id, $peerId]);

            if ($this->hasLiveCall($me->id)) {
                return $this->busy('You are already on a call.');
            }

            if ($this->hasLiveCall($peerId)) {
                return $this->busy('They are already on a call.');
            }

            $call = Call::create([
                'conversation_id' => $conversation->id,
                'type' => Call::TYPE_DIRECT,
                'caller_id' => $me->id,
                'callee_id' => $peerId,
                'status' => Call::STATUS_RINGING,
                'media' => $media,
            ]);

            $call->participants()->attach([
                $me->id => [
                    'status' => Call::PARTICIPANT_JOINED,
                    'joined_at' => now(),
                ],
                $peerId => [
                    'status' => Call::PARTICIPANT_INVITED,
                    'joined_at' => null,
                ],
            ]);

            // The caller's own request already tells us one side, and the callee's last live
            // session the other, so the badge can be honest before the phone even answers.
            $this->observePath($request, $call, $me->id);
            $this->observeInference($call, $peerId);

            $call = $this->loadCall($call);

            $this->broadcastSafely(new CallStarted($call));

            return $this->callResponse($request, $call, 201);
        });
    }

    private function storeGroupCall(
        Request $request,
        Conversation $conversation,
        User $me,
        string $media,
        UserPrivacyService $privacy,
    ): JsonResponse {
        $members = $conversation->participants()
            ->where('users.id', '!=', $me->id)
            ->get();

        if ($members->isEmpty()) {
            return response()->json(['message' => 'This group has no other members.'], 422);
        }

        return DB::transaction(function () use ($request, $conversation, $me, $media, $privacy, $members) {
            $this->lockUsers([$me->id, ...$members->pluck('id')->all()]);

            if ($this->hasLiveCall($me->id)) {
                return $this->busy('You are already on a call.');
            }

            $invitees = $members
                ->filter(fn (User $member) => ! $member->isDeactivated())
                ->filter(fn (User $member) => $privacy->canCall($me, $member))
                ->reject(fn (User $member) => $this->hasLiveCall($member->id))
                ->values();

            if ($invitees->isEmpty()) {
                return $this->busy('No one in this group is available for a call right now.');
            }

            $call = Call::create([
                'conversation_id' => $conversation->id,
                'type' => Call::TYPE_GROUP,
                'caller_id' => $me->id,
                'callee_id' => null,
                'status' => Call::STATUS_RINGING,
                'media' => $media,
            ]);

            $participants = [
                $me->id => [
                    'status' => Call::PARTICIPANT_JOINED,
                    'joined_at' => now(),
                ],
            ];

            foreach ($invitees as $invitee) {
                $participants[$invitee->id] = [
                    'status' => Call::PARTICIPANT_INVITED,
                    'joined_at' => null,
                ];
            }

            $call->participants()->attach($participants);

            $this->observePath($request, $call, $me->id);

            foreach ($invitees as $invitee) {
                $this->observeInference($call, $invitee->id);
            }

            $call = $this->loadCall($call);

            $this->broadcastSafely(new CallStarted($call));

            return $this->callResponse($request, $call, 201);
        });
    }

    public function show(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('view', $call);

        return $this->callResponse($request, $this->loadCall($call));
    }

    public function accept(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('respond', $call);

        $request->validate([
            'network_type' => ['nullable', 'string', Rule::in([...CallPath::IFACES, 'unknown'])],
        ]);

        $me = $request->user();

        $this->expireStaleCalls();

        return DB::transaction(function () use ($request, $call, $me) {
            $call = $this->lockCall($call);

            if ($call->isFinished()) {
                return response()->json(['message' => 'This call is no longer available.'], 409);
            }

            $status = $call->participantStatus($me->id);

            if ($status === Call::PARTICIPANT_JOINED) {
                return $this->callResponse($request, $this->loadCall($call));
            }

            if ($status !== null && $status !== Call::PARTICIPANT_INVITED) {
                return response()->json(['message' => 'You are no longer part of this call.'], 409);
            }

            $this->lockUsers($this->callUserIds($call));

            if ($this->hasLiveCall($me->id, $call->id)) {
                return $this->busy('You are already on a call.');
            }

            if ($call->isGroup()) {
                if ($status === null) {
                    return response()->json(['message' => 'You are not part of this call.'], 403);
                }

                $call->participants()->updateExistingPivot($me->id, [
                    'status' => Call::PARTICIPANT_JOINED,
                    'joined_at' => now(),
                    'left_at' => null,
                ]);

                if ($call->isRinging()) {
                    $call->forceFill([
                        'status' => Call::STATUS_ACTIVE,
                        'answered_at' => now(),
                    ])->save();
                }
            } else {
                if (! $call->isRinging()) {
                    return response()->json(['message' => 'This call is no longer ringing.'], 409);
                }

                $call->forceFill([
                    'status' => Call::STATUS_ACTIVE,
                    'answered_at' => now(),
                ])->save();

                $call->participants()->updateExistingPivot($me->id, [
                    'status' => Call::PARTICIPANT_JOINED,
                    'joined_at' => now(),
                    'left_at' => null,
                ]);
            }

            // Answering is the callee's first request on this call, which replaces the address we
            // inferred for them at ring time with one we actually saw.
            $this->observePath($request, $call, $me->id);

            $call = $this->loadCall($call);

            $this->broadcastSafely(new CallAnswered($call, $me->id));

            return $this->callResponse($request, $call);
        });
    }

    public function reject(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('respond', $call);

        $me = $request->user();

        return DB::transaction(function () use ($request, $call, $me) {
            $call = $this->lockCall($call);

            if ($call->isFinished()) {
                return $this->callResponse($request, $this->loadCall($call));
            }

            $status = $call->participantStatus($me->id);

            if ($status === Call::PARTICIPANT_DECLINED) {
                return $this->callResponse($request, $this->loadCall($call));
            }

            if ($status !== null && $status !== Call::PARTICIPANT_INVITED) {
                return response()->json(['message' => 'You can no longer decline this call.'], 409);
            }

            $call->participants()->updateExistingPivot($me->id, [
                'status' => Call::PARTICIPANT_DECLINED,
                'left_at' => now(),
            ]);

            if ($call->isGroup()) {
                $call = $this->loadCall($call);

                if ($call->invitedUserIds() === [] && count($call->joinedUserIds()) <= 1) {
                    $this->finish($call, $me->id, 'no_answer');
                } else {
                    $this->broadcastSafely(new CallParticipantUpdated($call, $me->id, 'declined'));
                }

                return $this->callResponse($request, $this->loadCall($call->fresh()));
            }

            $this->finish($call, $me->id, 'rejected');

            return $this->callResponse($request, $this->loadCall($call->fresh()));
        });
    }

    public function signal(SignalCallRequest $request, Call $call): Response
    {
        Gate::authorize('signal', $call);

        $me = $request->user();
        $type = $request->string('type')->toString();
        $payload = $request->array('payload');

        if ($type === 'path') {
            // Which candidate pair getStats() settled on matters to the label and to nobody else,
            // so this report is read here instead of being relayed to the other phone.
            $this->observePath($request, $call, $me->id, $payload);

            return response()->noContent();
        }

        $requestedTarget = $request->filled('to_user_id')
            ? $request->integer('to_user_id')
            : null;

        if ($call->isGroup()) {
            $targets = $requestedTarget !== null
                ? [$requestedTarget]
                : $call->otherJoinedUserIds($me->id);
        } else {
            $target = $requestedTarget ?? $call->otherUserId($me->id);

            if ($target === null) {
                return response()->noContent();
            }

            $targets = [$target];
        }

        if ($targets === []) {
            return response()->noContent();
        }

        $joined = $call->joinedUserIds();

        foreach ($targets as $target) {
            if ($target === $me->id || ! in_array($target, $joined, true)) {
                throw ValidationException::withMessages([
                    'to_user_id' => ['The selected participant is not in this call.'],
                ]);
            }

            $this->broadcastSafely(new CallSignal(
                $call,
                $me->id,
                $target,
                $type,
                $payload,
            ));
        }

        // Signalling is the only place the platform sees the SDP and the ICE candidates, so the
        // media path is read here rather than guessed from the fact that a call connected. Only
        // a signal that actually had somewhere to go is worth a write.
        $this->observePath($request, $call, $me->id, $payload);

        return response()->noContent();
    }

    public function end(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('end', $call);

        $me = $request->user();

        return DB::transaction(function () use ($request, $call, $me) {
            $call = $this->lockCall($call);

            if ($call->isFinished()) {
                return $this->callResponse($request, $this->loadCall($call));
            }

            $this->lockUsers($this->callUserIds($call));

            if ($call->isGroup()) {
                $status = $call->participantStatus($me->id);

                $call->participants()->updateExistingPivot($me->id, [
                    'status' => $status === Call::PARTICIPANT_INVITED
                        ? Call::PARTICIPANT_DECLINED
                        : Call::PARTICIPANT_LEFT,
                    'left_at' => now(),
                ]);

                $call = $this->loadCall($call);

                $reason = match (true) {
                    $call->isRinging() && $call->caller_id === $me->id => 'cancelled',
                    $call->isRinging() => 'rejected',
                    default => 'ended',
                };

                if ($call->caller_id === $me->id || count($call->joinedUserIds()) <= 1) {
                    $this->finish($call, $me->id, $reason);
                } else {
                    $this->broadcastSafely(new CallParticipantUpdated($call, $me->id, 'left'));
                }

                return $this->callResponse($request, $this->loadCall($call->fresh()));
            }

            $reason = match (true) {
                $call->isRinging() && $call->caller_id === $me->id => 'cancelled',
                $call->isRinging() => 'rejected',
                default => 'ended',
            };

            $call->participants()->updateExistingPivot($me->id, [
                'status' => Call::PARTICIPANT_LEFT,
                'left_at' => now(),
            ]);

            $this->finish($call, $me->id, $reason);

            return $this->callResponse($request, $this->loadCall($call->fresh()));
        });
    }

    private function finish(Call $call, int $endedBy, string $reason): void
    {
        if ($call->isFinished()) {
            return;
        }

        $call->forceFill([
            'status' => Call::STATUS_ENDED,
            'ended_reason' => $reason,
            'ended_at' => now(),
        ])->save();

        DB::table('call_participants')
            ->where('call_id', $call->id)
            ->whereIn('status', [Call::PARTICIPANT_INVITED, Call::PARTICIPANT_JOINED])
            ->update([
                'status' => Call::PARTICIPANT_LEFT,
                'left_at' => now(),
                'updated_at' => now(),
            ]);

        $call = $this->loadCall($call->fresh());

        $this->broadcastSafely(new CallEnded($call, $endedBy));
    }

    private function lockCall(Call $call): Call
    {
        return Call::query()
            ->whereKey($call->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  list<int|null>  $userIds
     */
    private function lockUsers(array $userIds): void
    {
        $ids = array_values(array_unique(array_filter(
            $userIds,
            fn (?int $id) => $id !== null,
        )));

        if ($ids === []) {
            return;
        }

        sort($ids);

        User::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * @return list<int>
     */
    private function callUserIds(Call $call): array
    {
        return array_values(array_unique(array_filter([
            $call->caller_id,
            $call->callee_id,
            ...$call->participantIds(),
        ], fn (?int $id) => $id !== null)));
    }

    private function hasLiveCall(int $userId, ?int $exceptCallId = null): bool
    {
        return Call::query()
            ->where(function ($query) {
                $query->where('status', Call::STATUS_ACTIVE)
                    ->orWhere(function ($query) {
                        $query->where('status', Call::STATUS_RINGING)
                            ->where('created_at', '>=', now()->subSeconds($this->ringingTimeout()));
                    });
            })
            ->where(function ($query) use ($userId) {
                $query->where('caller_id', $userId)
                    ->orWhere('callee_id', $userId)
                    ->orWhereHas('participants', fn ($participants) => $participants
                        ->where('users.id', $userId)
                        ->whereIn('call_participants.status', [
                            Call::PARTICIPANT_INVITED,
                            Call::PARTICIPANT_JOINED,
                        ]));
            })
            ->when($exceptCallId !== null, fn ($query) => $query->whereKeyNot($exceptCallId))
            ->exists();
    }

    private function expireStaleCalls(): void
    {
        app(CallExpiry::class)->expireStale();
    }

    /**
     * Fold what one request revealed about a participant into the call's media path label.
     *
     * @param  array<string, mixed>  $payload
     */
    private function observePath(Request $request, Call $call, int $userId, array $payload = []): void
    {
        $candidate = $payload['candidate'] ?? null;

        $facts = array_filter([
            'ip' => $request->ip(),
            'iface' => is_string($payload['network_type'] ?? null) ? $payload['network_type'] : $this->reportedIface($request),
            'pair' => is_string($payload['pair_type'] ?? null) ? $payload['pair_type'] : null,
            'sdp' => is_string($payload['sdp'] ?? null) ? $payload['sdp'] : null,
            'candidate' => is_array($candidate) || is_string($candidate) ? $candidate : null,
        ], fn ($value) => $value !== null);

        app(CallPath::class)->observe($call, $userId, $facts);
    }

    /**
     * Where we last saw this user, which is the only answer available before they touch the call.
     */
    private function observeInference(Call $call, int $userId): void
    {
        $path = app(CallPath::class);
        $ip = $path->inferredEgress($userId);

        if ($ip !== null) {
            $path->observe($call, $userId, ['ip' => $ip, 'ip_source' => 'device']);
        }
    }

    private function reportedIface(Request $request): ?string
    {
        $value = $request->input('network_type');

        return in_array($value, CallPath::IFACES, true) ? $value : null;
    }

    private function ringingTimeout(): int
    {
        return max(10, (int) config('atutu.calls.ringing_timeout', 90));
    }

    private function busy(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => 'busy'], 409);
    }

    private function loadCall(Call $call): Call
    {
        return $call->load(self::RELATIONS);
    }

    private function callResponse(Request $request, Call $call, int $status = 200): JsonResponse
    {
        return response()->json((new CallResource($call))->resolve($request), $status);
    }
}
