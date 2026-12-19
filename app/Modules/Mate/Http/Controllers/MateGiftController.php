<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Support\MateGifts;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sending a gift, which is where diamonds leave one member and land on another.
 *
 * The catalogue is read with the caller's balance attached so a phone can dim what is unaffordable
 * without a second round trip — an affordance that matters most in a live room, where the moment to
 * send is a few seconds long.
 */
class MateGiftController extends Controller
{
    public function __construct(private readonly MateGifts $gifts) {}

    /**
     * GET /api/v1/mate/gifts
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => ['gifts' => $this->gifts->catalogue($request->user())]]);
    }

    /**
     * POST /api/v1/mate/gifts
     *
     * Exactly one of `room_id`, `post_id` or `match_id` places the send; a gift with no place is
     * still allowed, and lands as a private one.
     */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'receiver_id' => ['required', 'integer', 'min:1'],
            'gift_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'message' => ['sometimes', 'nullable', 'string', 'max:191'],
            'room_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'post_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'match_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $this->gifts->send($request->user(), $data)], 201);
    }

    /**
     * GET /api/v1/mate/gifts/received
     */
    public function received(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['gifts' => $this->gifts->receivedBy($request->user(), (int) $request->query('limit', 20))],
        ]);
    }
}
