<?php

namespace App\Modules\Wallet\Http\Resources;

use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Wallet\Models\WalletTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WalletTransfer
 */
class WalletTransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['sender', 'recipient']);

        $viewer = $request->user();
        $isSender = $viewer !== null && $viewer->id === $this->sender_id;
        $isRecipient = $viewer !== null && $viewer->id === $this->recipient_id;
        $pending = $this->isPending() && ! $this->isExpired();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'kind' => $this->kind,
            'amount' => $this->amount,
            'fee' => (int) $this->fee,
            'note' => $this->note,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'sender' => new UserResource($this->sender),
            'recipient' => new UserResource($this->recipient),
            'conversation_id' => $this->conversation_id,
            'message_id' => $this->message_id,
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'returned_at' => optional($this->returned_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'role' => $isSender ? 'sender' : ($isRecipient ? 'recipient' : null),
            'can_accept' => $isRecipient && $pending,
            'can_return' => $pending && ($isSender || $isRecipient),
        ];
    }
}
