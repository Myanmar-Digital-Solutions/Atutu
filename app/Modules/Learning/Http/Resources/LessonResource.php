<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\CourseLesson;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CourseLesson
 */
class LessonResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $unlocked = (bool) ($this->unlocked ?? false);

        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'section_id' => $this->course_section_id,
            'title' => $this->title,
            'description' => $this->description,
            'duration_seconds' => (int) $this->duration_seconds,
            'is_preview' => (bool) $this->is_preview,
            'is_locked' => ! $unlocked,
            'video_url' => $unlocked ? $this->video_url : null,
            'position' => (int) $this->position,
            'is_completed' => (bool) ($this->is_completed ?? false),
            'watched_seconds' => (int) ($this->watched_seconds ?? 0),
        ];
    }
}
