<?php

namespace App\Modules\Chat\Http\Resources;

use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $me = $request->user();
        $participants = $this->relationLoaded('participants')
            ? $this->participants
            : $this->participants()->get();
        $others = $participants->filter(fn ($user) => $user->id !== $me?->id)->values();
        $peer = $others->first();
        $mine = $participants->first(fn ($user) => $user->id === $me?->id);
        $myPivot = $mine?->pivot;

        $peerLastRead = null;
        if (! $this->isGroup() && $peer !== null && ($peer->read_receipts ?? true)) {
            $peerLastRead = (int) ($peer->pivot?->last_read_message_id ?? 0);
        }

        $peerLastDelivered = null;
        if (! $this->isGroup() && $peer !== null && ($peer->read_receipts ?? true)) {
            $peerLastDelivered = (int) ($peer->pivot?->last_delivered_message_id ?? 0);
        }

        $allRead = null;
        if ($this->isGroup() && $others->isNotEmpty()) {
            $readers = $others->filter(fn ($user) => $user->read_receipts ?? true);

            if ($readers->isNotEmpty()) {
                $allRead = (int) $readers
                    ->map(fn ($user) => (int) ($user->pivot?->last_read_message_id ?? 0))
                    ->min();
            }
        }

        $allDelivered = null;
        if ($this->isGroup() && $others->isNotEmpty()) {
            $readers = $others->filter(fn ($user) => $user->read_receipts ?? true);

            if ($readers->isNotEmpty()) {
                $allDelivered = (int) $readers
                    ->map(fn ($user) => (int) ($user->pivot?->last_delivered_message_id ?? 0))
                    ->min();
            }
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->resolvedTitle($peer),
            'description' => $this->description,
            'avatar_url' => $this->isGroup()
                ? app(AvatarStorage::class)->url($this->avatar_url)
                : ($peer === null ? null : app(AvatarStorage::class)->visibleFor($peer, $me)),
            'peer' => ! $this->isGroup() && $peer ? new UserResource($peer) : null,
            'participants' => $participants
                ->map(fn ($user) => array_merge(
                    (new UserResource($user))->resolve($request),
                    [
                        'role' => $user->pivot?->role ?? 'member',
                        'last_read_message_id' => (int) ($user->pivot?->last_read_message_id ?? 0),
                    ],
                ))
                ->values()
                ->all(),
            'participant_count' => $participants->count(),
            'my_role' => $myPivot?->role ?? 'member',
            'last_message' => $this->lastMessage
                ? new MessageResource($this->lastMessage)
                : null,
            'last_message_at' => optional($this->last_message_at)->toIso8601String(),
            'pinned_message' => $this->whenLoaded(
                'pinnedMessage',
                fn () => $this->pinnedMessage
                    ? new MessageResource($this->pinnedMessage)
                    : null,
            ),
            'pinned_at' => optional($this->pinned_at)->toIso8601String(),
            'last_read_message_id' => (int) ($myPivot?->last_read_message_id ?? 0),
            'peer_last_read_message_id' => $peerLastRead,
            'all_read_message_id' => $allRead,
            'last_delivered_message_id' => (int) ($myPivot?->last_delivered_message_id ?? 0),
            'peer_last_delivered_message_id' => $peerLastDelivered,
            'all_delivered_message_id' => $allDelivered,
            'chat_pinned_at' => $this->iso($myPivot?->pinned_at),
            'muted_until' => $this->iso($myPivot?->muted_until),
            'archived_at' => $this->iso($myPivot?->archived_at),
            'draft' => $myPivot?->draft,
            'draft_updated_at' => $this->iso($myPivot?->draft_updated_at),
            'unread_count' => (int) ($this->unread_count ?? 0),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }

    private function resolvedTitle(mixed $peer): string
    {
        if ($this->isGroup()) {
            return $this->title ?: 'Group chat';
        }

        return $peer?->displayName() ?? 'Conversation';
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
