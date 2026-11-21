<?php

namespace App\Modules\Mindfulness\Http\Resources;

use App\Modules\Mindfulness\Models\PadedSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PadedSession
 */
class PadedSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_uuid' => $this->client_uuid,
            'beads_per_round' => (int) $this->beads_per_round,
            'target_rounds' => (int) $this->target_rounds,
            'completed_rounds' => (int) $this->completed_rounds,
            'bead_count' => (int) $this->bead_count,
            'duration_seconds' => (int) $this->duration_seconds,
            'is_completed' => (bool) $this->is_completed,
            'note' => $this->note,
            'started_at' => optional($this->started_at)->toIso8601String(),
            'ended_at' => optional($this->ended_at)->toIso8601String(),
        ];
    }
}
