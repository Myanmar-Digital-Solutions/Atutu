<?php

namespace App\Modules\PointBid\Http\Resources;

use App\Modules\PointBid\Models\PointBidDisputeMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\PointBid\Models\PointBidDispute
 */
class PointBidDisputeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'pointbid_private_transaction_id' => $this->pointbid_private_transaction_id,
            'marketplace_listing_id' => $this->marketplace_listing_id,
            'status' => $this->status,
            'reason' => $this->reason,
            'description' => $this->description,
            'opener_role' => $this->opener_role,
            'is_opener' => $viewer !== null && (int) $viewer->id === (int) $this->opener_id,
            'is_open' => $this->isOpen(),
            'amount_claimed' => $this->amount_claimed === null ? null : (int) $this->amount_claimed,
            'resolution' => $this->resolution,
            'resolution_note' => $this->when($viewer?->isAdmin() === true, $this->resolution_note),
            'refund_amount' => $this->refund_amount === null ? null : (int) $this->refund_amount,
            'seller_amount' => $this->seller_amount === null ? null : (int) $this->seller_amount,
            'opener' => $this->opener === null ? null : [
                'id' => $this->opener->id,
                'name' => $this->opener->displayName(),
                'username' => $this->opener->username,
            ],
            'respondent' => $this->respondent === null ? null : [
                'id' => $this->respondent->id,
                'name' => $this->respondent->displayName(),
                'username' => $this->respondent->username,
            ],
            'resolver' => $this->whenLoaded('resolver', fn () => $this->resolver === null ? null : [
                'id' => $this->resolver->id,
                'name' => $this->resolver->displayName(),
            ]),
            'messages' => $this->whenLoaded('messages', fn () => $this->messages
                ->map(fn (PointBidDisputeMessage $message) => [
                    'id' => $message->id,
                    'body' => $message->body,
                    'internal' => (bool) $message->internal,
                    'author' => $message->author === null ? null : [
                        'id' => $message->author->id,
                        'name' => $message->author->displayName(),
                        'username' => $message->author->username,
                    ],
                    'created_at' => optional($message->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'resolved_at' => optional($this->resolved_at)->toIso8601String(),
        ];
    }
}
