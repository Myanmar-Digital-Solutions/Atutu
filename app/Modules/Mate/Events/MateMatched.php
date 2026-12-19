<?php

namespace App\Modules\Mate\Events;

use App\Modules\Chat\Events\Concerns\BroadcastsToViewers;
use App\Modules\Mate\Models\MateMatch;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * "It's a match", pushed to both people the moment it happens.
 *
 * Sent on each member's own user channel rather than a shared one: the two of them are the only
 * audience, and a channel named after the pair would need its own authorisation callback in
 * routes/channels.php for no additional safety.
 */
final class MateMatched implements ShouldBroadcastNow
{
    use BroadcastsToViewers, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public MateMatch $match, public int $actorUserId) {}

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return $this->viewerChannels([
            (int) $this->match->lower_user_id,
            (int) $this->match->higher_user_id,
        ]);
    }

    public function broadcastAs(): string
    {
        return 'mate.matched';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'mate.matched',
            'match_id' => (int) $this->match->id,
            'conversation_id' => $this->match->conversation_id,
            'by_user_id' => $this->actorUserId,
            'at' => now()->toIso8601String(),
        ];
    }
}
