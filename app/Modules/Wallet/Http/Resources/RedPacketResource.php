<?php

namespace App\Modules\Wallet\Http\Resources;

use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\RedPacketClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RedPacket
 */
class RedPacketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['sender', 'claims.user']);

        $viewer = $request->user();
        $isSender = $viewer !== null && $viewer->id === $this->sender_id;
        $myClaim = $viewer === null
            ? null
            : $this->claims->firstWhere('user_id', $viewer->id);
        $active = $this->isActive() && ! $this->isExpired();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'share_code' => $this->share_code,
            'is_shared' => $this->isShared(),
            'type' => $this->type,
            'total_amount' => $this->total_amount,
            'total_count' => $this->total_count,
            'remaining_amount' => $this->remaining_amount,
            'remaining_count' => $this->remaining_count,
            'greeting' => $this->greeting,
            'status' => $this->status,
            'sender' => new UserResource($this->sender),
            'is_sender' => $isSender,
            'conversation' => $this->when(
                $this->relationLoaded('conversation') && $this->conversation !== null,
                function () use ($viewer): array {
                    $conversation = $this->conversation;
                    $participants = $conversation->relationLoaded('participants')
                        ? $conversation->participants
                        : $conversation->participants()->get();
                    $peer = $participants->first(fn ($user) => $user->id !== $viewer?->id);

                    return [
                        'id' => $conversation->id,
                        'type' => $conversation->type,
                        'title' => $conversation->isGroup()
                            ? ($conversation->title ?: 'Group chat')
                            : ($peer?->displayName() ?? 'Conversation'),
                        'avatar_url' => $conversation->isGroup()
                            ? app(AvatarStorage::class)->url($conversation->avatar_url)
                            : ($peer === null ? null : app(AvatarStorage::class)->visibleFor($peer, $viewer)),
                    ];
                },
            ),
            'conversation_id' => $this->conversation_id,
            'message_id' => $this->message_id,
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'claimed_amount' => $this->total_amount - $this->remaining_amount,
            'claimer_count' => $this->total_count - $this->remaining_count,
            'claimed_by_me' => $myClaim !== null,
            'my_amount' => $myClaim?->amount,
            'can_claim' => $viewer !== null
                && ! $isSender
                && $active
                && $myClaim === null
                && $this->remaining_count > 0
                && $this->remaining_amount > 0,
            'claims' => $this->claims
                ->sortByDesc('id')
                ->values()
                ->map(fn (RedPacketClaim $claim) => [
                    'id' => $claim->id,
                    'amount' => $claim->amount,
                    'user' => new UserResource($claim->user),
                    'created_at' => optional($claim->created_at)->toIso8601String(),
                ])
                ->all(),
        ];
    }
}
