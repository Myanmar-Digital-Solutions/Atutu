<?php

namespace App\Modules\Calls\Events;

use App\Modules\Calls\Events\Concerns\BroadcastsToCallParticipants;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallRecording;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast to every participant the moment capture begins. ShouldBroadcastNow is
 * required rather than preferred: a queued notice arrives after the person has
 * already been recorded for a few seconds.
 */
class CallRecordingStarted implements ShouldBroadcastNow
{
    use BroadcastsToCallParticipants, Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Call $call, public CallRecording $recording)
    {
        $this->call->loadMissing(['caller', 'callee', 'participants']);
        $this->recording->loadMissing('recorder');
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->callChannels($this->call);
    }

    public function broadcastAs(): string
    {
        return 'call.recording.started';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'call.recording.started',
            'call_id' => $this->call->id,
            'recording' => [
                'id' => $this->recording->id,
                'status' => $this->recording->status,
                'media' => $this->recording->media,
                'recorder_id' => $this->recording->recorder_id,
                'recorder_name' => $this->recording->recorder?->name,
                'started_at' => $this->recording->started_at?->toIso8601String(),
            ],
        ];
    }
}
