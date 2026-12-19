<?php

namespace App\Modules\Voice\Http\Resources;

use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Support\VoicePresets;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a member sees about their own recording.
 *
 * Two URLs ship with every row: the one the player opens (which follows the member's
 * trim) and the one a download or a share sheet uses. They are separate signed links
 * because "play this" and "give me the file" are different intentions, and a client
 * should not have to re-request to change its mind.
 */
class VoiceRecordingResource extends JsonResource
{
    public function __construct(private readonly VoiceRecording $model)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $files = app(VoiceStorage::class);
        $mode = VoicePresets::find((string) $this->model->mode);

        return [
            'id' => (int) $this->model->id,
            'title' => (string) $this->model->title,
            'mode' => (string) $this->model->mode,
            'mode_label' => $mode['label'] ?? (string) $this->model->mode,
            'format' => (string) $this->model->format,
            'mime' => (string) $this->model->mime,
            'codec' => $this->model->codec,
            'sample_rate' => (int) $this->model->sample_rate,
            'bit_rate' => $this->model->bit_rate === null ? null : (int) $this->model->bit_rate,
            'channels' => (int) $this->model->channels,
            'duration_ms' => (int) $this->model->duration_ms,
            'duration_seconds' => $this->model->seconds(),
            'size_bytes' => (int) $this->model->size_bytes,
            'held_bytes' => $this->model->heldBytes(),
            'peaks' => $this->model->peaks ?? [],
            'is_favorite' => (bool) $this->model->is_favorite,
            'note' => $this->model->note,
            'source' => (string) $this->model->source,
            'device' => $this->model->device,
            'tags' => $this->model->relationLoaded('tags')
                ? $this->model->tags->map(fn ($tag): array => [
                    'id' => (int) $tag->id,
                    'name' => (string) $tag->name,
                    'color' => $tag->color,
                ])->values()->all()
                : [],
            'marks' => $this->model->relationLoaded('marks')
                ? $this->model->marks->map(fn ($mark): array => [
                    'id' => (int) $mark->id,
                    'position_ms' => (int) $mark->position_ms,
                    'label' => $mark->label,
                ])->values()->all()
                : [],
            'edit' => $this->model->hasEdit() ? [
                'start_ms' => (int) ($this->model->edit['start_ms'] ?? 0),
                'end_ms' => (int) ($this->model->edit['end_ms'] ?? 0),
                'duration_ms' => (int) $this->model->edit_duration_ms,
                'size_bytes' => (int) $this->model->edit_bytes,
                'trimmed_at' => $this->model->edit['trimmed_at'] ?? null,
            ] : null,
            'url' => $files->url($this->model),
            'original_url' => $files->url($this->model, 'original'),
            'download_url' => $files->attachmentUrl($this->model),
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
