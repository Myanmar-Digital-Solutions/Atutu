<?php

namespace App\Modules\Chat\Http\Resources;

use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Services\LocationShareService;
use App\Modules\HireMe\Http\Resources\HireOfferResource;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Http\Resources\RedPacketResource;
use App\Modules\Wallet\Http\Resources\WalletTransferResource;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\WalletTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'body' => $this->body,
            'type' => $this->type,
            'client_id' => $this->client_id,
            'reply_to_id' => $this->reply_to_id,
            'reply_to' => $this->whenLoaded('replyTo', function () {
                $reply = $this->replyTo;

                if ($reply === null) {
                    return null;
                }

                return [
                    'id' => $reply->id,
                    'body' => $reply->trashed() ? null : $reply->body,
                    'type' => $reply->type,
                    'sender_name' => $reply->relationLoaded('sender')
                        ? $reply->sender?->name
                        : null,
                    'deleted' => $reply->trashed(),
                ];
            }),
            'reactions' => $this->whenLoaded('reactions', fn () => $this->reactions
                ->groupBy('emoji')
                ->map(fn ($group, $emoji) => [
                    'emoji' => $emoji,
                    'count' => $group->count(),
                    'user_ids' => $group->pluck('user_id')->values()->all(),
                ])
                ->sortByDesc('count')
                ->values()
                ->all()),
            'attachment' => $this->attachmentPayload(),
            'transfer' => $this->when(
                $this->type === 'transfer',
                fn () => $this->referencePayload($request, WalletTransfer::class),
            ),
            'red_packet' => $this->when(
                $this->type === 'red_packet',
                fn () => $this->referencePayload($request, RedPacket::class),
            ),
            'hire_offer' => $this->when(
                $this->type === 'hire_offer',
                fn () => $this->referencePayload($request, HireOffer::class),
            ),
            'location' => $this->when(
                $this->type === 'location',
                fn () => $this->locationPayload($request),
            ),
            'edited_at' => optional($this->edited_at)->toIso8601String(),
            'sender' => $this->whenLoaded('sender', fn () => new UserResource($this->sender)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param  class-string  $expected
     * @return array<string, mixed>|null
     */
    private function referencePayload(Request $request, string $expected): ?array
    {
        if (! $this->resource->relationLoaded('reference')) {
            $this->resource->loadMissing('reference');
        }

        $reference = $this->reference;

        if (! $reference instanceof $expected) {
            return null;
        }

        return match ($expected) {
            WalletTransfer::class => (new WalletTransferResource($reference))->resolve($request),
            RedPacket::class => (new RedPacketResource($reference))->resolve($request),
            HireOffer::class => (new HireOfferResource(
                $reference->loadMissing(['professional', 'profile', 'request']),
            ))->resolve($request),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationPayload(Request $request): ?array
    {
        if (! $this->resource->relationLoaded('reference')) {
            $this->resource->loadMissing('reference');
        }

        $share = $this->reference;

        if (! $share instanceof LocationShare) {
            return null;
        }

        $viewer = $request->user();
        $locations = app(LocationShareService::class);

        $canView = $viewer instanceof User && $locations->canView($viewer, $share);
        $canManage = $viewer instanceof User && $locations->canManage($viewer, $share);

        // Coordinates are intentionally omitted from message payloads; clients
        // read them from the location-share endpoint so restricted viewers can
        // never receive them through a conversation broadcast.
        return (new LocationShareResource($share))
            ->withPermission($canView, $canManage)
            ->resolve($request);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function attachmentPayload(): ?array
    {
        if ($this->attachment_path === null) {
            return null;
        }

        return [
            'url' => $this->resource->attachmentUrl(),
            'name' => $this->attachment_name,
            'mime' => $this->attachment_mime,
            'size' => (int) ($this->attachment_size ?? 0),
            'duration_ms' => $this->attachment_duration === null
                ? null
                : (int) $this->attachment_duration,
            'width' => $this->attachment_width === null ? null : (int) $this->attachment_width,
            'height' => $this->attachment_height === null ? null : (int) $this->attachment_height,
        ];
    }
}
