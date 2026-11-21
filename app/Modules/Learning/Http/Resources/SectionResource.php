<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\CourseSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CourseSection
 */
class SectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'position' => (int) $this->position,
            'lessons_count' => $this->whenLoaded('lessons', fn () => $this->lessons->count(), (int) ($this->lessons_count ?? 0)),
            'duration_seconds' => $this->whenLoaded('lessons', fn () => (int) $this->lessons->sum('duration_seconds'), 0),
            'lessons' => $this->whenLoaded('lessons', fn () => LessonResource::collection($this->lessons)->resolve($request)),
        ];
    }
}
