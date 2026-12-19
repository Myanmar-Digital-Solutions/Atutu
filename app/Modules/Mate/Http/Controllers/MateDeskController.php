<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Models\MateVoiceSession;
use App\Modules\Mate\Support\MateDiamonds;
use App\Modules\Mate\Support\MateIdentity;
use App\Modules\Mate\Support\MateRooms;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The tile's landing screen, and the only place a member edits what strangers see.
 *
 * `index()` answers the question a returning member actually has — what happened while I was
 * away — with counts and the state of the wallet, never a deck. Dealing cards is a separate call
 * because a deck consumes the daily budget, and a launch icon should not spend it.
 */
class MateDeskController extends Controller
{
    public function __construct(
        private readonly MateIdentity $identity,
        private readonly MateDiamonds $diamonds,
        private readonly MateRooms $rooms,
    ) {}

    /**
     * GET /api/v1/mate
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->identity->show($user) + [
                'wallet' => $this->diamonds->balance($user),
                'my_rooms' => $this->rooms->openFor($user),
                'counts' => [
                    'matches' => MateMatch::query()
                        ->where(fn ($q) => $q->where('lower_user_id', $user->id)->orWhere('higher_user_id', $user->id))
                        ->where('is_archived', false)
                        ->count(),
                    'likes_received' => (int) MateSwipe::query()->where('to_user_id', $user->id)
                        ->whereIn('action', MateSwipe::LIKES)->count(),
                    'in_queue' => MateVoiceSession::query()
                        ->where(fn ($q) => $q->where('initiator_user_id', $user->id)->orWhere('responder_user_id', $user->id))
                        ->whereIn('status', ['waiting', 'claimed', 'live'])
                        ->exists(),
                ],
            ],
        ]);
    }

    /**
     * PATCH /api/v1/mate/profile
     *
     * Handle, bio, the two directions a member is willing to be shown for, city and interests.
     * Everything is optional so a screen can save a single field without echoing the rest.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'handle' => ['sometimes', 'nullable', 'string', 'max:24'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:280'],
            'gender' => ['sometimes', 'nullable', Rule::in(['female', 'male', 'other'])],
            'seeking' => ['sometimes', 'nullable', Rule::in(['female', 'male', 'everyone'])],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'interests' => ['sometimes', 'array', 'max:12'],
            'interests.*' => ['string', 'max:24'],
            'is_discoverable' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->identity->update($request->user(), $data)]);
    }

    /**
     * POST /api/v1/mate/voice-intro
     *
     * The recorded intro the voice game plays before a call starts. Passing `clear` instead of a file
     * deletes it; the old recording is removed with it so a member who erases their voice is not
     * still discoverable through a file the disk no longer mentions.
     */
    public function voiceIntro(Request $request): JsonResponse
    {
        $data = $request->validate([
            'voice' => ['sometimes', 'file', 'mimes:webm,ogg,opus,m4a,mp3,wav', 'max:10240'],
            'seconds' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'clear' => ['sometimes', 'boolean'],
        ]);

        $upload = $request->boolean('clear') || ! $request->hasFile('voice') ? null : $request->file('voice');

        return response()->json([
            'data' => $this->identity->voiceIntro($request->user(), $upload, $data['seconds'] ?? null),
        ]);
    }

    /**
     * DELETE /api/v1/mate/me
     *
     * Wipes this member's Mate presence. Kept far from account deletion on purpose: a member who
     * wants out of the dating vertical should not have to leave the platform to prove it.
     */
    public function forget(Request $request): JsonResponse
    {
        $this->identity->forget($request->user());

        return response()->json(['data' => ['erased' => true]]);
    }
}
