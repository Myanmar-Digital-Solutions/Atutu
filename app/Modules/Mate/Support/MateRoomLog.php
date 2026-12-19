<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Events\MateRoomTick;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateRoomMessage;

/**
 * The one way anything gets written into a room's live scroll.
 *
 * A gift, a seat change and a chat line all end up here so the broadcast shape is identical and
 * the transcript row is always created — a room whose scroll is not the same list its members
 * saw is a room that cannot be moderated after a report.
 */
final class MateRoomLog
{
    /**
     * Rows older than this are dropped by the prune command; the window is what a member can
     * scroll back through when they reopen the room.
     */
    public const KEEP_DAYS = 14;

    public function record(
        MateRoom $room,
        ?int $userId,
        string $kind,
        string $body,
        ?int $giftSendId = null,
        bool $broadcast = true,
    ): MateRoomMessage {
        $message = MateRoomMessage::query()->create([
            'room_id' => $room->id,
            'user_id' => $userId,
            'kind' => in_array($kind, MateRoomMessage::KINDS, true) ? $kind : 'system',
            'body' => mb_substr($body, 0, 500),
            'gift_send_id' => $giftSendId,
        ]);

        MateRoom::query()->where('id', $room->id)->update(['last_active_at' => now()]);

        if ($broadcast) {
            MateRoomTick::dispatch($room, $kind, $message->toClient());
        }

        return $message;
    }
}
