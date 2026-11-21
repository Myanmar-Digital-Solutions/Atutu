<?php

namespace App\Modules\Chat\Platform;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Services\SystemMessageService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Posts a mini app's line into a conversation the member already belongs to.
 *
 * Sharing is expressed as text rather than a record pointer so a caller never names
 * a class it does not own; the deep link the client should follow is already on the
 * card the caller was handed by the platform.
 */
final class ShareIntoChat implements CapabilityHandler
{
    public function __construct(private readonly SystemMessageService $messages) {}

    public function capability(): string
    {
        return 'chat.share';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'conversation_id' => ['required', 'integer', 'min:1'],
            'message' => ['required', 'string', 'max:500'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if ($actor === null) {
            return CapabilityResult::denied('chat.share needs a signed-in member.');
        }

        $conversation = Conversation::query()->find((int) $request->required('conversation_id'));

        if ($conversation === null) {
            throw ValidationException::withMessages([
                'conversation_id' => ['The selected conversation is invalid.'],
            ]);
        }

        Gate::forUser($actor)->authorize('send', $conversation);

        $message = $this->messages->write(
            $conversation,
            $actor,
            (string) $request->required('message'),
        );

        return CapabilityResult::ok([
            'message_id' => $message->id,
            'conversation_id' => $conversation->id,
        ], 'Shared to chat.');
    }
}
