<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateRoomMessage;
use App\Modules\Mate\Support\MateRooms;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Party chat over HTTP.
 *
 * A room is a slow poll plus a broadcast: `show()` is the whole state, `ping()` is what a client
 * calls every few seconds when the socket is not attached. Both answer from the same rows, so a
 * member who never opens a WebSocket still sees the same scroll in the same order.
 */
class MateRoomController extends Controller
{
    public function __construct(private readonly MateRooms $rooms) {}

    /**
     * GET /api/v1/mate/rooms
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['rooms' => $this->rooms->browse($request->user(), (int) $request->query('limit', 20))],
        ]);
    }

    /**
     * POST /api/v1/mate/rooms
     *
     * Multipart when a cover comes along, plain JSON when it does not — the fields are the same,
     * so a client that cannot build a form body still opens a room.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'topic' => ['sometimes', 'nullable', 'string', 'max:140'],
            'capacity' => ['sometimes', 'integer', 'min:2', 'max:12'],
            'visibility' => ['sometimes', Rule::in(MateRoom::VISIBILITY)],
            'tags' => ['sometimes', 'array', 'max:5'],
            'tags.*' => ['string', 'max:20'],
            'cover' => ['sometimes', 'file', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
        ]);

        $data['cover'] = $request->hasFile('cover') ? $request->file('cover') : null;

        return response()->json(['data' => $this->rooms->create($request->user(), $data)], 201);
    }

    /**
     * GET /api/v1/mate/rooms/{room}
     */
    public function show(Request $request, MateRoom $room): JsonResponse
    {
        return response()->json(['data' => $this->rooms->show($request->user(), $room)]);
    }

    /**
     * POST /api/v1/mate/rooms/{room}/join
     *
     * `speaker` asks for a microphone on the way in. A full room refuses that request by name
     * rather than seating the member as a listener without saying so, so the shell can offer the
     * listener door instead of pretending a microphone appeared.
     */
    public function join(Request $request, MateRoom $room): JsonResponse
    {
        $data = $request->validate([
            'role' => ['sometimes', Rule::in(['speaker', 'listener'])],
        ]);

        return response()->json(['data' => $this->rooms->join($request->user(), $room, (string) ($data['role'] ?? 'listener'))]);
    }

    /**
     * DELETE /api/v1/mate/rooms/{room}/join
     */
    public function leave(Request $request, MateRoom $room): JsonResponse
    {
        $this->rooms->leave($request->user(), $room);

        return response()->json(['data' => ['left' => true]]);
    }

    /**
     * PATCH /api/v1/mate/rooms/{room}/mic
     */
    public function mic(Request $request, MateRoom $room): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', Rule::in(MateRoom::MIC_STATES)],
        ]);

        return response()->json(['data' => $this->rooms->setMic($request->user(), $room, (string) $data['state'])]);
    }

    /**
     * PATCH /api/v1/mate/rooms/{room}/members/{member}
     *
     * Hosts only. Raising a listener is the interaction a room exists for, so it is its own door
     * rather than a flag on the join call. `{member}` is the user id on the seat, not the seat row.
     */
    public function role(Request $request, MateRoom $room, int $member): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(['host', 'speaker', 'listener'])],
        ]);

        return response()->json([
            'data' => $this->rooms->setRole($request->user(), $room, $member, (string) $data['role']),
        ]);
    }

    /**
     * POST /api/v1/mate/rooms/{room}/messages
     */
    public function say(Request $request, MateRoom $room): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->rooms->say($request->user(), $room, (string) $data['body'])]);
    }

    /**
     * GET /api/v1/mate/rooms/{room}/ping?since=
     *
     * The cheap refresh: the lines since a cursor, plus who is holding a microphone now. A client
     * that has the socket open calls this on reconnect only, to catch what it missed.
     */
    public function ping(Request $request, MateRoom $room): JsonResponse
    {
        $since = max(0, (int) $request->query('since', 0));

        return response()->json([
            'data' => [
                'room_id' => (int) $room->id,
                'is_open' => (bool) $room->is_open,
                'messages' => $room->messages()
                    ->with('profile:id,user_id,handle,avatar_seed')
                    ->where('id', '>', $since)
                    ->orderBy('id')
                    ->limit(60)
                    ->get()
                    ->map(fn (MateRoomMessage $line): array => $line->toClient())
                    ->all(),
                'members' => $room->members()->whereNull('left_at')->orderBy('id')->get()
                    ->map(fn ($seat): array => $seat->toClient($room->mayManage((int) $request->user()->id)))
                    ->values()
                    ->all(),
                'seats_left' => $room->seatsLeft(),
                'last_id' => (int) $room->messages()->max('id'),
            ],
        ]);
    }

    /**
     * DELETE /api/v1/mate/rooms/{room}
     */
    public function close(Request $request, MateRoom $room): JsonResponse
    {
        $this->rooms->close($request->user(), $room);

        return response()->json(['data' => ['closed' => true]]);
    }
}
