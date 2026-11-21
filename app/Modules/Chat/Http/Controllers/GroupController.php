<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Events\ConversationRemoved;
use App\Modules\Chat\Events\ConversationUpdated;
use App\Modules\Chat\Http\Resources\ConversationResource;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Services\SystemMessageService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use App\Modules\Wallet\Services\RedPacketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GroupController extends Controller
{
    use BroadcastsSafely;

    public function update(
        Request $request,
        Conversation $conversation,
        SystemMessageService $systemMessages,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);
        $this->assertAdmin($conversation, $request->user());

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $changes = [];

        if (array_key_exists('title', $validated)) {
            $title = trim($validated['title']);

            if ($title === '') {
                throw ValidationException::withMessages(['title' => ['Give your group a name.']]);
            }

            if ($title !== $conversation->title) {
                $conversation->title = $title;
                $changes[] = 'name';
                $systemMessages->write(
                    $conversation,
                    $request->user(),
                    $request->user()->displayName().' changed the group name to "'.$title.'"',
                );
            }
        }

        if (array_key_exists('description', $validated)) {
            $conversation->description = $validated['description'];
        }

        if ($conversation->isDirty()) {
            $conversation->save();
        }

        $this->broadcastSafely(new ConversationUpdated($conversation));

        $audit->log('conversation.group_updated', $request->user(), $conversation, [
            'changes' => $changes,
        ]);

        return $this->conversationResponse($request, $conversation);
    }

    public function avatar(
        Request $request,
        Conversation $conversation,
        AuditLogger $audit,
        AvatarStorage $avatars,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);
        $this->assertAdmin($conversation, $request->user());

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $avatars->delete($conversation->avatar_url);
        $conversation->forceFill([
            'avatar_url' => $avatars->store($request->file('avatar'), 'groups/'.$conversation->id),
        ])->save();

        $this->broadcastSafely(new ConversationUpdated($conversation));
        $audit->log('conversation.group_avatar_updated', $request->user(), $conversation);

        return $this->conversationResponse($request, $conversation);
    }

    public function participants(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);

        $conversation->load([
            'participants',
            'lastMessage.sender',
            'pinnedMessage.sender',
        ]);

        return $this->conversationResponse($request, $conversation);
    }

    public function addParticipants(
        Request $request,
        Conversation $conversation,
        SystemMessageService $systemMessages,
        AuditLogger $audit,
        UserPrivacyService $privacy,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);
        $this->assertAdmin($conversation, $request->user());

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ]);

        $existingIds = $conversation->participants()->pluck('users.id')->all();
        $newIds = collect($validated['user_ids'])
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => in_array($id, $existingIds, true))
            ->unique()
            ->values();

        if ($newIds->isEmpty()) {
            return $this->conversationResponse($request, $conversation);
        }

        $users = User::query()
            ->whereKey($newIds->all())
            ->whereNull('deactivated_at')
            ->get();

        if ($users->count() !== $newIds->count()) {
            throw ValidationException::withMessages([
                'user_ids' => ['One or more selected members are not available.'],
            ]);
        }

        foreach ($users as $user) {
            if (! $privacy->canStartConversation($request->user(), $user)) {
                return response()->json(
                    ['message' => 'You cannot start a conversation with this person.'],
                    403,
                );
            }
        }

        $conversation->participants()->attach($users->pluck('id')->all(), [
            'role' => Conversation::ROLE_MEMBER,
        ]);

        $names = $users->map(fn (User $user) => $user->displayName())->implode(', ');
        $systemMessages->write(
            $conversation,
            $request->user(),
            $request->user()->displayName().' added '.$names,
        );

        $this->broadcastSafely(new ConversationUpdated($conversation));

        $audit->log('conversation.participants_added', $request->user(), $conversation, [
            'user_ids' => $users->pluck('id')->all(),
        ]);

        return $this->conversationResponse($request, $conversation);
    }

    public function removeParticipant(
        Request $request,
        Conversation $conversation,
        User $user,
        SystemMessageService $systemMessages,
        AuditLogger $audit,
        RedPacketService $redPackets,
    ): Response {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);

        $me = $request->user();
        $target = $conversation->participants()->whereKey($user->id)->first();

        if ($target === null) {
            abort(404);
        }

        $myRole = $this->roleOf($conversation, $me->id);
        $targetRole = $target->pivot?->role;

        if ($user->id !== $me->id) {
            $this->assertAdmin($conversation, $me);

            if ($targetRole === Conversation::ROLE_OWNER) {
                abort(403, 'The group owner cannot be removed.');
            }

            if ($myRole === Conversation::ROLE_ADMIN && $targetRole === Conversation::ROLE_ADMIN) {
                abort(403, 'Only the owner can remove an admin.');
            }
        }

        $others = $conversation->participants()
            ->whereKeyNot($user->id)
            ->get();

        $newOwner = null;

        DB::transaction(function () use ($conversation, $user, $targetRole, $others, &$newOwner) {
            $conversation->participants()->detach($user->id);

            if ($targetRole === Conversation::ROLE_OWNER && $others->isNotEmpty()) {
                $newOwner = $others
                    ->sortBy(fn (User $member) => $member->pivot?->created_at)
                    ->first();

                if ($newOwner !== null) {
                    $conversation->participants()->updateExistingPivot(
                        $newOwner->id,
                        ['role' => Conversation::ROLE_OWNER],
                    );
                }
            }
        });

        $isSelf = $user->id === $me->id;

        if ($others->isEmpty()) {
            DB::transaction(function () use ($conversation, $redPackets): void {
                $redPackets->settleForConversation($conversation);
                $conversation->delete();
            });

            $this->broadcastSafely(new ConversationRemoved($user->id, $conversation->id));
            $audit->log('conversation.deleted', $me, $conversation, [
                'user_id' => $user->id,
            ]);

            return response()->noContent();
        }

        $message = $isSelf
            ? $me->displayName().' left the group'
            : $me->displayName().' removed '.$user->displayName();

        if ($newOwner !== null) {
            $message .= '. '.$newOwner->displayName().' is now the owner';
        }

        $systemMessages->write($conversation, $me, $message);

        $this->broadcastSafely(new ConversationUpdated($conversation));
        $this->broadcastSafely(new ConversationRemoved($user->id, $conversation->id));

        $audit->log(
            $isSelf ? 'conversation.left' : 'conversation.participant_removed',
            $me,
            $conversation,
            ['user_id' => $user->id],
        );

        return response()->noContent();
    }

    public function promote(
        Request $request,
        Conversation $conversation,
        User $user,
        SystemMessageService $systemMessages,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);
        $this->assertAdmin($conversation, $request->user());

        $target = $conversation->participants()->whereKey($user->id)->first();

        if ($target === null) {
            abort(404);
        }

        if ($target->pivot?->role === Conversation::ROLE_OWNER) {
            abort(422, 'The group owner already has full rights.');
        }

        $conversation->participants()->updateExistingPivot(
            $user->id,
            ['role' => Conversation::ROLE_ADMIN],
        );

        $systemMessages->write(
            $conversation,
            $request->user(),
            $request->user()->displayName().' promoted '.$user->displayName().' to admin',
        );

        $this->broadcastSafely(new ConversationUpdated($conversation));
        $audit->log('conversation.participant_promoted', $request->user(), $conversation, [
            'user_id' => $user->id,
        ]);

        return $this->conversationResponse($request, $conversation);
    }

    public function demote(
        Request $request,
        Conversation $conversation,
        User $user,
        SystemMessageService $systemMessages,
        AuditLogger $audit,
    ): JsonResponse {
        Gate::authorize('view', $conversation);
        $this->assertGroup($conversation);

        if ($this->roleOf($conversation, $request->user()->id) !== Conversation::ROLE_OWNER) {
            abort(403, 'Only the group owner can change admin rights.');
        }

        $target = $conversation->participants()->whereKey($user->id)->first();

        if ($target === null) {
            abort(404);
        }

        if ($target->pivot?->role === Conversation::ROLE_OWNER) {
            abort(422, 'The group owner cannot be demoted.');
        }

        $conversation->participants()->updateExistingPivot(
            $user->id,
            ['role' => Conversation::ROLE_MEMBER],
        );

        $systemMessages->write(
            $conversation,
            $request->user(),
            $request->user()->displayName().' removed admin rights from '.$user->displayName(),
        );

        $this->broadcastSafely(new ConversationUpdated($conversation));
        $audit->log('conversation.participant_demoted', $request->user(), $conversation, [
            'user_id' => $user->id,
        ]);

        return $this->conversationResponse($request, $conversation);
    }

    private function assertGroup(Conversation $conversation): void
    {
        if (! $conversation->isGroup()) {
            abort(422, 'This action is only available for group chats.');
        }
    }

    private function assertAdmin(Conversation $conversation, User $user): void
    {
        $role = $this->roleOf($conversation, $user->id);

        if (! in_array($role, [Conversation::ROLE_OWNER, Conversation::ROLE_ADMIN], true)) {
            abort(403, 'Only group admins can do that.');
        }
    }

    private function roleOf(Conversation $conversation, int $userId): ?string
    {
        return $conversation->participants()
            ->whereKey($userId)
            ->first()
            ?->pivot
            ?->role;
    }

    private function conversationResponse(Request $request, Conversation $conversation): JsonResponse
    {
        $conversation->load([
            'participants',
            'lastMessage.sender',
            'pinnedMessage.sender',
        ]);
        $conversation->setAttribute('unread_count', 0);

        return response()->json(
            (new ConversationResource($conversation))->resolve($request),
        );
    }

}
