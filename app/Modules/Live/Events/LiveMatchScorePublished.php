<?php

namespace App\Modules\Live\Events;

use App\Modules\Live\Events\Concerns\BroadcastsToLiveMatchChannel;
use App\Modules\Live\Models\LiveMatch;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Somebody in the commentary box typed a score.
 *
 * A phone cannot wait for the next replay of a goal, so the hub pushes the line to
 * every open player the moment the console saves it.
 */
class LiveMatchScorePublished implements ShouldBroadcastNow
{
    use BroadcastsToLiveMatchChannel, Dispatchable, InteractsWithSockets;

    public function __construct(
        public LiveMatch $match,
        public ?string $scoreLine = null,
    ) {}

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return $this->matchChannels($this->match);
    }

    public function broadcastAs(): string
    {
        return 'match.score';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'match.score',
            'match_id' => (int) $this->match->id,
            'slug' => $this->match->slug,
            'state' => $this->match->state(),
            'score_a' => $this->match->score_a,
            'score_b' => $this->match->score_b,
            'score' => $this->scoreLine ?? $this->match->scoreLine(),
            'result_note' => $this->match->result_note,
            'posted_at' => now()->toIso8601String(),
        ];
    }
}
