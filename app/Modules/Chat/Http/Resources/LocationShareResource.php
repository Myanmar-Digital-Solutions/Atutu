<?php

namespace App\Modules\Chat\Http\Resources;

use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LocationShareResource extends JsonResource
{
    private bool $withCoordinates = false;

    private bool $withTrail = false;

    private ?bool $canView = null;

    private ?bool $canManage = null;

    public function withCoordinates(bool $include = true): static
    {
        $this->withCoordinates = $include;

        return $this;
    }

    public function withTrail(bool $include = true): static
    {
        $this->withTrail = $include;

        return $this;
    }

    public function withPermission(?bool $canView, ?bool $canManage = null): static
    {
        $this->canView = $canView;
        $this->canManage = $canManage;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $restricted = $this->canView === false;

        $data = [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'message_id' => $this->message_id,
            'user_id' => $this->user_id,
            'is_live' => $this->isLive(),
            'audience' => $this->audience,
            'status' => $this->effectiveStatus(),
            'stopped_at' => optional($this->stopped_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'sharer' => $this->whenLoaded('user', fn () => new UserResource($this->user)),
        ];

        if (! $restricted) {
            $data += [
                'source_type' => $this->source_type,
                'source_id' => $this->source_id,
                'label' => $this->label,
                'address' => $this->address,
                'expires_at' => optional($this->expires_at)->toIso8601String(),
                'last_updated_at' => optional($this->lastPointedAt())->toIso8601String(),
            ];
        }

        if ($this->canView !== null || $this->canManage !== null) {
            $data['permission'] = [
                'can_view' => (bool) $this->canView,
                'can_manage' => (bool) $this->canManage,
            ];
        }

        if ($this->withCoordinates && ! $restricted) {
            $data += [
                'latitude' => (float) $this->latitude,
                'longitude' => (float) $this->longitude,
                'accuracy_m' => $this->accuracy_m === null ? null : (float) $this->accuracy_m,
                'heading' => $this->heading === null ? null : (float) $this->heading,
                'speed_kph' => $this->speed_kph === null ? null : (float) $this->speed_kph,
                'recorded_at' => optional($this->lastPointedAt())->toIso8601String(),
            ];
        }

        if ($this->withTrail && ! $restricted) {
            $limit = max(1, (int) config('atutu.locations.trail_limit', 50));

            $data['trail'] = $this->updates()
                ->reorder()
                ->latest('id')
                ->limit($limit)
                ->get()
                ->reverse()
                ->values()
                ->map(fn ($point) => [
                    'latitude' => (float) $point->latitude,
                    'longitude' => (float) $point->longitude,
                    'accuracy_m' => $point->accuracy_m === null ? null : (float) $point->accuracy_m,
                    'heading' => $point->heading === null ? null : (float) $point->heading,
                    'speed_kph' => $point->speed_kph === null ? null : (float) $point->speed_kph,
                    'recorded_at' => optional($point->recorded_at ?? $point->created_at)->toIso8601String(),
                ])
                ->all();
        }

        return $data;
    }
}
