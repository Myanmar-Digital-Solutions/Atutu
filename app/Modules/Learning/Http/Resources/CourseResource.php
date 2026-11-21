<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Course
 */
class CourseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'subtitle' => $this->subtitle,
            'description' => $this->description,
            'category' => $this->category,
            'level' => $this->level,
            'language' => $this->language,
            'thumbnail_url' => $this->thumbnail_url,
            'promo_video_url' => $this->promo_video_url,
            'price' => (int) $this->price,
            'currency' => $this->currency,
            'is_free' => $this->isFree(),
            'outcomes' => $this->outcomes ?? [],
            'requirements' => $this->requirements ?? [],
            'audience' => $this->audience ?? [],
            'lessons_count' => (int) $this->lessons_count,
            'total_duration_seconds' => (int) $this->total_duration_seconds,
            'students_count' => (int) $this->students_count,
            'rating_avg' => round((float) $this->rating_avg, 2),
            'reviews_count' => (int) $this->reviews_count,
            'is_published' => (bool) $this->is_published,
            'is_featured' => (bool) $this->is_featured,
            'published_at' => optional($this->published_at)->toIso8601String(),
            'is_mine' => $viewer !== null && $this->isOwnedBy($viewer),
            'is_enrolled' => (bool) ($this->is_enrolled ?? false),
            'progress_percent' => (int) ($this->progress_percent ?? 0),
            'last_lesson_id' => $this->last_lesson_id,
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'certificate' => $this->when(
                array_key_exists('certificate', $this->resource->getAttributes())
                    && $this->resource->certificate !== null,
                fn () => (new CourseCertificateResource($this->resource->certificate))->resolve($request),
            ),
            'business' => $this->whenLoaded('business', fn () => $this->business === null ? null : [
                'id' => $this->business->id,
                'name' => $this->business->name,
                'slug' => $this->business->slug,
                'category' => $this->business->category,
                'logo_url' => $this->business->logo_url,
            ]),
            'instructor' => $this->whenLoaded('instructor', fn () => $this->instructor === null ? null : [
                'id' => $this->instructor->id,
                'name' => $this->instructor->displayName(),
                'username' => $this->instructor->username,
                'avatar_url' => $this->instructor->avatar_url,
                'headline' => $this->instructor->instructorProfile?->headline,
                'bio' => $this->instructor->instructorProfile?->bio,
                'website' => $this->instructor->instructorProfile?->website,
            ]),
            'sections' => $this->whenLoaded('sections', fn () => SectionResource::collection($this->sections)->resolve($request)),
            'my_review' => $this->when(
                $this->my_review !== null,
                fn () => (new CourseReviewResource($this->my_review))->resolve($request),
            ),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
