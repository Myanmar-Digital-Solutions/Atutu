<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Http\Resources\CourseResource;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Learning\Services\LearningService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InstructorController extends Controller
{
    public function profile(Request $request): JsonResponse
    {
        $profile = InstructorProfile::query()->firstOrCreate([
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'data' => [
                'headline' => $profile->headline,
                'bio' => $profile->bio,
                'website' => $profile->website,
            ],
        ]);
    }

    public function updateProfile(Request $request, LearningService $service): JsonResponse
    {
        $validated = $request->validate([
            'headline' => ['nullable', 'string', 'max:160'],
            'bio' => ['nullable', 'string', 'max:5000'],
            'website' => ['nullable', 'url', 'max:255'],
        ]);

        $profile = $service->updateInstructorProfile($request->user(), $validated);

        return response()->json([
            'data' => [
                'headline' => $profile->headline,
                'bio' => $profile->bio,
                'website' => $profile->website,
            ],
        ]);
    }

    public function overview(Request $request, LearningService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->overview($request->user()),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $courses = Course::query()
            ->where('user_id', $request->user()->id)
            ->with(['instructor.instructorProfile', 'business'])
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $courses
                ->map(fn (Course $course) => (new CourseResource($course))->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request, LearningService $service): JsonResponse
    {
        $validated = $this->validateCourse($request, $service, true);

        $course = $service->createCourse($request->user(), $validated);
        $course->load(['instructor.instructorProfile', 'business']);

        return response()->json([
            'data' => (new CourseResource($course))->resolve($request),
        ], 201);
    }

    public function update(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $course);

        $validated = $this->validateCourse($request, $service, false);

        $course = $service->updateCourse($course, $validated);
        $course->load(['instructor.instructorProfile', 'business']);

        return response()->json([
            'data' => (new CourseResource($course))->resolve($request),
        ]);
    }

    public function destroy(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $course);

        if ($course->enrollments()->exists()) {
            abort(409, 'Students are already enrolled. Unpublish the course instead of deleting it.');
        }

        $course->forceDelete();

        return response()->json(['success' => true, 'data' => ['deleted' => true]]);
    }

    public function publish(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $course);

        $course = $service->publish($course);
        $course->load(['instructor.instructorProfile', 'business']);

        return response()->json([
            'data' => (new CourseResource($course))->resolve($request),
        ]);
    }

    public function unpublish(Request $request, Course $course, LearningService $service): JsonResponse
    {
        $service->assertOwner($request->user(), $course);

        $course = $service->unpublish($course);
        $course->load(['instructor.instructorProfile', 'business']);

        return response()->json([
            'data' => (new CourseResource($course))->resolve($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCourse(Request $request, LearningService $service, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$presence, 'string', 'max:160'],
            'subtitle' => ['nullable', 'string', 'max:240'],
            'description' => ['nullable', 'string', 'max:20000'],
            'category' => [$presence, Rule::in(Course::CATEGORIES)],
            'level' => [$presence, Rule::in(Course::LEVELS)],
            'language' => ['nullable', 'string', 'max:10'],
            'business_id' => ['nullable', 'integer', 'min:1'],
            'thumbnail_url' => ['nullable', 'url', 'max:500'],
            'promo_video_url' => ['nullable', 'url', 'max:500'],
            'price' => ['nullable', 'integer', 'min:0', 'max:'.$service->maxPrice()],
            'outcomes' => ['nullable', 'array', 'max:20'],
            'outcomes.*' => ['string', 'max:300'],
            'requirements' => ['nullable', 'array', 'max:20'],
            'requirements.*' => ['string', 'max:300'],
            'audience' => ['nullable', 'array', 'max:20'],
            'audience.*' => ['string', 'max:300'],
        ]);
    }
}
