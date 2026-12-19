<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MateVoiceSession;
use App\Modules\Mate\Support\MateVoice;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The voice game's HTTP shape: get in line, start, stop, keep.
 *
 * Nothing here carries audio. `connect` hands the client the peer's account id once the date is
 * live, and the platform's own Call stack does the rest — WebRTC, TURN credentials, ringing the
 * other device. A second call path inside Mate would be a second thing to fix, and only one of
 * them would ever get the repair.
 */
class MateVoiceController extends Controller
{
    public function __construct(private readonly MateVoice $voice) {}

    /**
     * GET /api/v1/mate/voice
     *
     * Reads the seat the member already has open. Deliberately not the queue call: a screen that
     * enrols you just because you looked at it spends an allowance you never agreed to spend.
     */
    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->voice->status($request->user())]);
    }

    /**
     * POST /api/v1/mate/voice
     *
     * Idempotent by design: calling it again while a seat is open returns the same seat, so a
     * client that retries on a dropped connection cannot end up queued twice.
     */
    public function queue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(MateVoiceSession::MODES)],
        ]);

        return response()->json([
            'data' => $this->voice->queue($request->user(), (string) ($data['mode'] ?? 'speed')),
        ]);
    }

    /**
     * POST /api/v1/mate/voice/{session}/begin
     */
    public function begin(Request $request, int $session): JsonResponse
    {
        return response()->json(['data' => $this->voice->begin($request->user(), $session)]);
    }

    /**
     * POST /api/v1/mate/voice/{session}/end
     */
    public function end(Request $request, int $session): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['sometimes', Rule::in(MateVoiceSession::END_REASONS)],
        ]);

        return response()->json([
            'data' => $this->voice->end($request->user(), $session, (string) ($data['reason'] ?? 'timer')),
        ]);
    }

    /**
     * POST /api/v1/mate/voice/{session}/keep
     *
     * Two yeses open a thread. One yes leaves the member waiting, which is the answer the screen
     * needs in order to say "still in the room" instead of pretending the call ended.
     */
    public function keep(Request $request, int $session): JsonResponse
    {
        return response()->json(['data' => $this->voice->keep($request->user(), $session)]);
    }

    /**
     * DELETE /api/v1/mate/voice/{session}
     */
    public function cancel(Request $request, int $session): JsonResponse
    {
        $this->voice->cancel($request->user(), $session);

        return response()->json(['data' => ['cancelled' => true]]);
    }
}
