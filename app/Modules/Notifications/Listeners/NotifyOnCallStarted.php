<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Calls\Events\CallStarted;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyOnCallStarted implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(private readonly NotificationService $notifications) {}

    public function handle(CallStarted $event): void
    {
        try {
            $call = $event->call;

            $recipients = $call->isGroup()
                ? $call->invitedUserIds()
                : array_filter([$call->callee_id]);

            $caller = $call->caller;
            $media = $call->isVideo() ? 'video' : 'audio';
            $title = $call->isGroup()
                ? ($call->conversation?->title ?: 'Group call')
                : (($caller?->displayName() ?? 'Someone').' is calling');

            foreach ($recipients as $recipientId) {
                if ($recipientId === $call->caller_id) {
                    continue;
                }

                $this->notifications->notify(
                    $recipientId,
                    'call',
                    $title,
                    $call->isGroup()
                        ? 'Incoming group '.$media.' call'
                        : 'Incoming '.$media.' call',
                    [
                        'call_id' => $call->id,
                        'conversation_id' => $call->conversation_id,
                        'media' => $media,
                        'call_type' => $call->type,
                    ],
                );
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
