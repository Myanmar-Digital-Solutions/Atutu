<?php

namespace App\Modules\BusinessAccounts\Http\Resources;

use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BusinessBroadcast
 */
class BusinessBroadcastResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->audience,
            'status' => $this->status,
            'filters' => $this->filters ?? [],
            'audience_count' => $this->audience_count,
            'sent_count' => $this->sent_count,
            'scheduled_for' => optional($this->scheduled_for)->toIso8601String(),
            'sent_at' => optional($this->sent_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'failure_reason' => $this->failure_reason,
            'is_editable' => $this->isEditable(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
