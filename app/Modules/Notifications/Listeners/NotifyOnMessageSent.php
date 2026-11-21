<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;

class NotifyOnMessageSent implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(private readonly NotificationService $notifications) {}

    public function handle(MessageSent $event): void
    {
        try {
            $message = $event->message;

            if ($message->type === 'system') {
                return;
            }

            $conversation = $message->conversation()->with('participants')->first();

            if ($conversation === null) {
                return;
            }

            $recipients = $conversation->participants
                ->where('id', '!=', $message->user_id)
                ->filter(function ($user): bool {
                    $mutedUntil = $user->pivot?->muted_until;

                    return $mutedUntil === null || Carbon::parse($mutedUntil)->isPast();
                })
                ->pluck('id');

            if ($recipients->isEmpty()) {
                return;
            }

            $preview = mb_substr($message->body, 0, 140);

            if ($preview === '') {
                $preview = match ($message->type) {
                    'image' => 'Photo',
                    'video' => 'Video',
                    'voice' => 'Voice message',
                    'audio' => 'Audio',
                    default => 'Attachment',
                };
            }

            $sender = $message->sender;
            $title = $conversation->type === 'group'
                ? ($conversation->title ?: 'Group chat')
                : ($sender?->displayName() ?? 'New message');

            if ($conversation->type === 'group' && $sender !== null) {
                $preview = $sender->displayName().': '.$preview;
            }

            $this->notifications->notifyMany(
                $recipients,
                'message',
                $title,
                $preview,
                [
                    'conversation_id' => $message->conversation_id,
                    'message_id' => $message->id,
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
