<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Calls\Events\CallStarted;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

class SendPushOnCallStarted implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(private readonly PushSender $push) {}

    public function handle(CallStarted $event): void
    {
        try {
            $call = $event->call;

            $recipients = $call->isGroup()
                ? $call->invitedUserIds()
                : array_filter([$call->callee_id]);

            if ($recipients === []) {
                return;
            }

            $recipients = User::query()
                ->whereKey($recipients)
                ->where('push_notifications', true)
                ->pluck('id')
                ->all();

            if ($recipients === []) {
                return;
            }

            $tokens = DeviceToken::query()
                ->whereIn('user_id', $recipients)
                ->pluck('token')
                ->all();

            if ($tokens === []) {
                return;
            }

            $caller = $call->caller?->displayName() ?? 'Someone';

            $this->push->send(
                $tokens,
                $call->isGroup() ? 'Incoming group call' : 'Incoming call',
                $call->isGroup()
                    ? $caller.' started a call in '.($call->conversation?->title ?: 'your group')
                    : $caller.' is calling you.',
                [
                    'type' => 'call',
                    'call_id' => $call->id,
                    'conversation_id' => $call->conversation_id,
                    'call_type' => $call->type,
                    'media' => $call->media,
                    'caller_id' => (string) $call->caller_id,
                ],
                [
                    // The ringing channel is what lets a phone raise this above a chat
                    // banner; the collapse key keeps a retried ring from stacking into
                    // three notifications for one call, and the ttl stops a ring that
                    // nobody answered from appearing minutes after it ended.
                    'channel_id' => 'calls',
                    'tag' => 'call-'.$call->id,
                    'collapse_key' => 'call-'.$call->id,
                    'notification_priority' => 'max',
                    'ttl' => max(10, (int) config('atutu.calls.ringing_timeout', 90)),
                ],
            );
        } catch (\Throwable $exception) {
            Log::warning('Call push notification failed.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
