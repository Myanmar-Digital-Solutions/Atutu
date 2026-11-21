<?php

namespace App\Modules\Integrations\Listeners;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\Models\DeviceToken;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

class SendPushOnMessageSent implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(private readonly PushSender $push) {}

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
                ->filter(function ($user) {
                    if (! (bool) $user->push_notifications) {
                        return false;
                    }

                    $mutedUntil = $user->pivot?->muted_until;

                    return $mutedUntil === null
                        || \Illuminate\Support\Carbon::parse($mutedUntil)->isPast();
                });

            if ($recipients->isEmpty()) {
                return;
            }

            $tokensByUser = DeviceToken::query()
                ->whereIn('user_id', $recipients->pluck('id'))
                ->get()
                ->groupBy('user_id');

            $previewTokens = [];
            $hiddenTokens = [];

            foreach ($recipients as $user) {
                $tokens = $tokensByUser->get($user->id, collect())
                    ->pluck('token')
                    ->all();

                if ($tokens === []) {
                    continue;
                }

                if ((bool) $user->push_previews) {
                    $previewTokens = array_merge($previewTokens, $tokens);
                } else {
                    $hiddenTokens = array_merge($hiddenTokens, $tokens);
                }
            }

            if ($previewTokens === [] && $hiddenTokens === []) {
                return;
            }

            $sender = $message->sender ?? User::find($message->user_id);
            $senderName = $sender?->displayName() ?? 'Someone';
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

            $title = $sender?->displayName() ?? 'Atutu';

            if ($conversation->type === 'group') {
                $title = $conversation->title ?: 'Group chat';
                $preview = $senderName.': '.$preview;
            }

            $data = [
                'type' => 'message',
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
            ];

            if ($previewTokens !== []) {
                $this->push->send($previewTokens, $title, $preview, $data);
            }

            if ($hiddenTokens !== []) {
                $this->push->send(
                    $hiddenTokens,
                    $title,
                    $conversation->type === 'group' ? 'New messages' : 'New message',
                    $data,
                );
            }
        } catch (\Throwable $exception) {
            Log::warning('Message push notification failed.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
