<?php

namespace App\Modules\Notifications\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Services\NotificationService;

/**
 * Delivers an inbox notification on behalf of the mini app that asked.
 *
 * A caller that names no type inherits one under its own slug, which keeps the
 * notification routable: the deep-link resolver matches on the app prefix, so a
 * stray `order.paid` from Mindfulness would open a screen nobody owns.
 */
final class SendNotification implements CapabilityHandler
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function capability(): string
    {
        return 'notifications.send';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['nullable', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:500'],
            'data' => ['nullable', 'array'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $recipient = $request->has('user_id') ? $request->user('user_id') : $request->actor;

        if ($recipient === null) {
            return CapabilityResult::denied('notifications.send needs a recipient.');
        }

        $type = (string) ($request->string('type')
            ?? ($request->consumerSlug ?? 'platform').'.platform_event');

        $notification = $this->notifications->notify(
            $recipient,
            $type,
            (string) $request->required('title'),
            $request->string('body'),
            $request->array('data'),
        );

        if (! $notification instanceof UserNotification) {
            return CapabilityResult::failed('The notification could not be delivered.', 502);
        }

        return CapabilityResult::ok([
            'notification_id' => $notification->id,
            'type' => $notification->type,
        ], 'Notification queued.');
    }
}
