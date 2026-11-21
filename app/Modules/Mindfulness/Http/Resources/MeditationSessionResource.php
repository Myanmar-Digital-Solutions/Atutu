<?php

namespace App\Modules\Mindfulness\Http\Resources;

use App\Modules\Mindfulness\Models\MeditationSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MeditationSession
 */
class MeditationSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'meditation_type' => $this->meditation_type,
            'item_id' => $this->item_id,
            'item' => $this->whenLoaded('item', fn () => $this->item === null ? null : (new MindfulnessItemResource($this->item))->resolve($request)),
            'duration_seconds' => (int) $this->duration_seconds,
            'is_completed' => (bool) $this->is_completed,
            'mood_note' => $this->mood_note,
            'started_at' => optional($this->started_at)->toIso8601String(),
            'ended_at' => optional($this->ended_at)->toIso8601String(),
        ];
    }
}
