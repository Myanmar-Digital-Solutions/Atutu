<?php

namespace App\Modules\Calls\Http\Resources;

use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Support\CallPath;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CallResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'type' => $this->type ?? Call::TYPE_DIRECT,
            'caller_id' => $this->caller_id,
            'callee_id' => $this->callee_id,
            'status' => $this->status,
            'media' => $this->media ?? Call::MEDIA_AUDIO,
            'outcome' => $this->outcome(),
            'ended_reason' => $this->ended_reason,
            'media_path' => $this->media_path ?? CallPath::PATH_UNKNOWN,
            'path_source' => $this->path_source,
            'over_wifi' => $this->overWifi(),
            'is_wifi_call' => $this->isWifiCall(),
            'duration_seconds' => $this->durationSeconds(),
            'answered_at' => optional($this->answered_at)->toIso8601String(),
            'ended_at' => optional($this->ended_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'conversation_title' => $this->whenLoaded(
                'conversation',
                fn () => $this->conversation?->isGroup()
                    ? ($this->conversation->title ?: 'Group call')
                    : null,
            ),
            'participants' => $this->whenLoaded('participants', fn () => $this->participants
                ->map(fn ($user) => array_merge(
                    (new UserResource($user))->resolve($request),
                    [
                        'call_status' => $user->pivot?->status ?? Call::PARTICIPANT_INVITED,
                        'is_caller' => $user->id === $this->caller_id,
                        'joined_at' => optional($user->pivot?->joined_at)->toIso8601String(),
                        'left_at' => optional($user->pivot?->left_at)->toIso8601String(),
                    ],
                ))
                ->values()
                ->all()),
            'caller' => $this->whenLoaded('caller', fn () => new UserResource($this->caller)),
            'callee' => $this->whenLoaded('callee', fn () => $this->callee ? new UserResource($this->callee) : null),
        ];
    }
}
