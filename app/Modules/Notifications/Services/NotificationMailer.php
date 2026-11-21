<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class NotificationMailer
{
    /**
     * Mail is an opt-in side channel. A delivery failure must never break the
     * in-app notification that was already persisted, so everything is guarded
     * and wrapped. Returns true when a message was actually dispatched.
     */
    public function send(UserNotification $notification): bool
    {
        if (! $this->enabledFor($notification->type)) {
            return false;
        }

        try {
            $user = User::query()->find($notification->user_id);

            if ($user === null) {
                return false;
            }

            $email = trim((string) $user->email);

            if ($email === '') {
                return false;
            }

            Mail::to($email)->send(new NotificationMail($notification));

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Notification email failed.', [
                'notification_id' => $notification->id,
                'type' => $notification->type,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function enabledFor(string $type): bool
    {
        if (! (bool) config('atutu.notifications.channels.mail.enabled', false)) {
            return false;
        }

        $types = config('atutu.notifications.channels.mail.types', []);

        return $types === [] || in_array($type, $types, true);
    }
}
