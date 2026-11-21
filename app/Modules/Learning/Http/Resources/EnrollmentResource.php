<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\CourseEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CourseEnrollment
 */
class EnrollmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'price_paid' => (int) $this->price_paid,
            'currency' => $this->currency,
            'progress_percent' => (int) $this->progress_percent,
            'last_lesson_id' => $this->last_lesson_id,
            'enrolled_at' => optional($this->enrolled_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'certificate' => $this->whenLoaded(
                'certificate',
                fn () => $this->certificate === null
                    ? null
                    : (new CourseCertificateResource($this->certificate))->resolve($request),
            ),
            'course' => $this->whenLoaded(
                'course',
                fn () => (new CourseResource($this->course))->resolve($request),
            ),
        ];
    }
}
