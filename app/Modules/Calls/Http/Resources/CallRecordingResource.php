<?php

namespace App\Modules\Calls\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CallRecordingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'call_id' => $this->call_id,
            'conversation_id' => $this->conversation_id,
            'recorder_id' => $this->recorder_id,
            'recorder_name' => $this->whenLoaded('recorder', fn () => $this->recorder?->name),
            'status' => $this->status,
            'media' => $this->media,
            'is_recording' => $this->isRecording(),
            'has_file' => $this->isDownloadable(),
            'size_bytes' => $this->size_bytes,
            'duration_seconds' => $this->duration_seconds,
            'stop_reason' => $this->stop_reason,
            'stopped_by' => $this->stopped_by,
            'started_at' => optional($this->started_at)->toIso8601String(),
            'stopped_at' => optional($this->stopped_at)->toIso8601String(),
            'available_at' => optional($this->available_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            // Only ever present once bytes actually exist; the route itself
            // re-authorises, so this is a convenience and not a capability.
            'download_url' => $this->isDownloadable()
                ? url("/api/v1/call-recordings/{$this->id}/file")
                : null,
        ];
    }
}
