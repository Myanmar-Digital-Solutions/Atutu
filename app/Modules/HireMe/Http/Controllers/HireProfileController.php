<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Http\Resources\HireProfileResource;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Services\HireMeService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class HireProfileController extends Controller
{
    public function meta(Request $request, HireMeService $service): JsonResponse
    {
        return response()->json(['data' => $service->meta($request->user())]);
    }

    public function index(Request $request, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'profession' => ['nullable', Rule::exists('hire_professions', 'code')],
            'provider_type' => ['nullable', Rule::in(HireProfile::PROVIDER_TYPES)],
            'online' => ['nullable', 'boolean'],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:50'],
            'sort' => ['nullable', Rule::in(['rating', 'distance', 'price_low', 'price_high', 'experience'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $request->attributes->set(
            'hire_viewer_profile',
            HireProfile::query()->where('user_id', $request->user()->id)->first(),
        );

        $profiles = $service->browseProfessionals($validated, $request->user());

        return response()->json([
            'data' => $profiles
                ->map(fn (HireProfile $profile) => (new HireProfileResource($profile))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function matches(Request $request, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'online' => ['nullable', 'boolean'],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:50'],
            'sort' => ['nullable', Rule::in(['rating', 'distance', 'price_low', 'price_high', 'experience'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $viewer = $request->user();
        $viewerProfile = $service->viewerProfile($viewer);

        $request->attributes->set('hire_viewer_profile', $viewerProfile);

        $profiles = $service->matchProfessionals($viewer, $validated);
        $profession = $viewerProfile?->professionDefinition;

        return response()->json([
            'data' => $profiles
                ->map(fn (HireProfile $profile) => (new HireProfileResource($profile))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'profession' => $viewerProfile?->profession,
                'profession_label' => $profession?->name_en
                    ?? ($viewerProfile === null ? null : Str::headline($viewerProfile->profession)),
                'profession_label_mm' => $profession?->name_mm,
                'requires_profile' => $viewerProfile === null,
                'total' => $profiles->count(),
            ],
        ]);
    }

    public function show(Request $request, HireProfile $profile): JsonResponse
    {
        $viewer = $request->user();

        abort_if(! $profile->isApproved() && $profile->user_id !== $viewer->id, 404);

        $profile->load('user');

        return response()->json([
            'data' => (new HireProfileResource($profile))->resolve($request),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $profile = HireProfile::query()
            ->where('user_id', $request->user()->id)
            ->with('user')
            ->first();

        return response()->json([
            'data' => $profile === null
                ? null
                : (new HireProfileResource($profile))->resolve($request),
        ]);
    }

    public function update(Request $request, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'provider_type' => ['nullable', Rule::in(HireProfile::PROVIDER_TYPES)],
            'profession' => ['required', 'string', 'max:50', Rule::exists('hire_professions', 'code')],
            'headline' => ['required', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:4000'],
            'business_name' => ['nullable', 'string', 'max:160'],
            'license_number' => ['nullable', 'string', 'max:80'],
            'credentials' => ['nullable', 'string', 'max:4000'],
            'hourly_rate' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'experience_years' => ['nullable', 'integer', 'min:0', 'max:70'],
            'service_radius_km' => ['nullable', 'integer', 'min:1', 'max:100'],
            'base_address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'resubmit' => ['nullable', 'boolean'],
        ]);

        $profile = $service->upsertProfile($request->user(), $validated);

        return response()->json([
            'data' => (new HireProfileResource($profile))->resolve($request),
        ], $profile->wasRecentlyCreated ? 201 : 200);
    }

    public function availability(Request $request, HireMeService $service): JsonResponse
    {
        $validated = $request->validate([
            'online' => ['required', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $profile = $service->updateAvailability(
            $request->user(),
            filter_var($validated['online'], FILTER_VALIDATE_BOOLEAN),
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
        );

        return response()->json([
            'data' => (new HireProfileResource($profile))->resolve($request),
        ]);
    }
}
