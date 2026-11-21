<?php

namespace App\Modules\PublicServices\Http\Controllers;

use App\Modules\PublicServices\Http\Resources\PublicServiceDetailResource;
use App\Modules\PublicServices\Http\Resources\PublicServiceOfficeResource;
use App\Modules\PublicServices\Http\Resources\PublicServiceResource;
use App\Modules\PublicServices\Models\PublicService;
use App\Modules\PublicServices\Models\PublicServiceOffice;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublicServiceController extends Controller
{
    public function meta(Request $request): JsonResponse
    {
        $counts = PublicService::query()
            ->active()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $cities = PublicServiceOffice::query()
            ->whereHas('services', fn ($query) => $query->where('is_active', true))
            ->orderBy('city')
            ->distinct()
            ->pluck('city');

        $featured = PublicService::query()
            ->active()
            ->where('is_featured', true)
            ->with('office')
            ->orderBy('name')
            ->limit(6)
            ->get();

        return response()->json([
            'categories' => collect(PublicService::CATEGORIES)
                ->map(fn (string $label, string $key) => [
                    'key' => $key,
                    'label' => $label,
                    'count' => (int) ($counts[$key] ?? 0),
                ])
                ->filter(fn (array $category) => $category['count'] > 0)
                ->values(),
            'featured' => PublicServiceResource::collection($featured)->resolve($request),
            'cities' => $cities->values(),
            'stats' => [
                'services' => PublicService::query()->active()->count(),
                'offices' => PublicServiceOffice::query()->count(),
                'free' => PublicService::query()->active()->where('fee', 0)->count(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', Rule::in(array_keys(PublicService::CATEGORIES))],
            'city' => ['nullable', 'string', 'max:60'],
            'featured' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);
        $page = (int) ($validated['page'] ?? 1);
        $term = trim((string) ($validated['q'] ?? ''));

        $query = PublicService::query()
            ->active()
            ->with('office')
            ->search($term)
            ->when(! empty($validated['category']), fn ($query) => $query->where('category', $validated['category']))
            ->when(! empty($validated['city']), fn ($query) => $query->whereHas('office', fn ($office) => $office->where('city', $validated['city'])))
            ->when($request->boolean('featured'), fn ($query) => $query->where('is_featured', true))
            ->orderByDesc('is_featured')
            ->orderBy('name');

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $limit)->get();

        return response()->json([
            'data' => PublicServiceResource::collection($rows)->resolve($request),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'returned' => $rows->count(),
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }

    public function offices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'city' => ['nullable', 'string', 'max:60'],
        ]);

        $offices = PublicServiceOffice::query()
            ->withCount(['services' => fn ($query) => $query->where('is_active', true)])
            ->when(! empty($validated['city']), fn ($query) => $query->where('city', $validated['city']))
            ->orderBy('city')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => PublicServiceOfficeResource::collection($offices)->resolve($request),
            'cities' => PublicServiceOffice::query()->orderBy('city')->distinct()->pluck('city')->values(),
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $service = PublicService::query()
            ->active()
            ->with('office')
            ->where('slug', $slug)
            ->firstOrFail();

        $related = PublicService::query()
            ->active()
            ->with('office')
            ->where('category', $service->category)
            ->whereKeyNot($service->id)
            ->orderBy('name')
            ->limit(6)
            ->get();

        return response()->json([
            'data' => (new PublicServiceDetailResource($service))->resolve($request),
            'related' => PublicServiceResource::collection($related)->resolve($request),
        ]);
    }
}
