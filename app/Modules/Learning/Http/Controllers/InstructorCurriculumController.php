<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Http\Resources\LessonResource;
use App\Modules\Learning\Http\Resources\SectionResource;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstructorCurriculumController extends Controller
{
    public function storeSection(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $course);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $section = $service->addSection($course, $validated);

        return response()->json([
            'data' => (new SectionResource($section->load('lessons')))->resolve($request),
        ], 201);
    }

    public function updateSection(Request $request, CourseSection $section, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $section->course);

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);

        $section = $service->updateSection($section, $validated);

        return response()->json([
            'data' => (new SectionResource($section->load('lessons')))->resolve($request),
        ]);
    }

    public function destroySection(Request $request, CourseSection $section, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $section->course);

        $service->deleteSection($section);

        return response()->json(['success' => true, 'data' => ['deleted' => true]]);
    }

    public function storeLesson(Request $request, CourseSection $section, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $section->course);

        $validated = $this->validateLesson($request, true);

        $lesson = $service->addLesson($section, $validated);
        $lesson->setAttribute('unlocked', true);

        return response()->json([
            'data' => (new LessonResource($lesson))->resolve($request),
        ], 201);
    }

    public function updateLesson(Request $request, CourseLesson $lesson, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $lesson->course);

        $validated = $this->validateLesson($request, false);

        $lesson = $service->updateLesson($lesson, $validated);
        $lesson->setAttribute('unlocked', true);

        return response()->json([
            'data' => (new LessonResource($lesson))->resolve($request),
        ]);
    }

    public function destroyLesson(Request $request, CourseLesson $lesson, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $lesson->course);

        $service->deleteLesson($lesson);

        return response()->json(['success' => true, 'data' => ['deleted' => true]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLesson(Request $request, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$presence, 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'video_url' => ['nullable', 'url', 'max:500'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'is_preview' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);
    }
}
