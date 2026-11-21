<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Http\Resources\CourseCertificateResource;
use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseCertificate;
use App\Modules\Learning\Services\CertificateService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $certificates = CourseCertificate::query()
            ->with(['course', 'business', 'issuer'])
            ->where('user_id', $request->user()->id)
            ->latest('issued_at')
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $certificates
                ->map(fn (CourseCertificate $certificate) => (new CourseCertificateResource($certificate))->resolve($request))
                ->all(),
        ]);
    }

    public function forCourse(Request $request, Course $course): JsonResponse
    {
        abort_unless($course->isVisibleTo($request->user()), 404);

        $certificate = CourseCertificate::query()
            ->with(['course', 'business', 'issuer'])
            ->where('course_id', $course->id)
            ->where('user_id', $request->user()->id)
            ->first();

        abort_if($certificate === null, 404, 'Complete this course to earn its certificate.');

        return response()->json([
            'data' => (new CourseCertificateResource($certificate))->resolve($request),
        ]);
    }

    public function show(Request $request, CourseCertificate $certificate): JsonResponse
    {
        abort_unless($this->canView($request, $certificate), 403);

        $certificate->load(['course', 'business', 'issuer']);

        return response()->json([
            'data' => (new CourseCertificateResource($certificate))->resolve($request),
        ]);
    }

    public function revoke(
        Request $request,
        CourseCertificate $certificate,
        CertificateService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $certificate = $service->revoke(
            $certificate,
            $request->user(),
            $validated['reason'] ?? null,
        );

        $certificate->load(['course', 'business', 'issuer']);

        return response()->json([
            'data' => (new CourseCertificateResource($certificate))->resolve($request),
        ]);
    }

    private function canView(Request $request, CourseCertificate $certificate): bool
    {
        $viewer = $request->user();

        if ($certificate->user_id === $viewer->id) {
            return true;
        }

        if ($certificate->canBeManagedBy($viewer)) {
            return true;
        }

        // Employers can inspect any certificate a candidate attached to their application.
        return $certificate->applications()
            ->whereHas('job', fn (Builder $query) => $query->where('user_id', $viewer->id))
            ->exists();
    }
}
