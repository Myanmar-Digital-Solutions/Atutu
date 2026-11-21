<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\MiniAppResource;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Services\MiniAppStatusService;
use App\Modules\MiniApps\Services\RecentAppService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MiniAppController extends Controller
{
    public function __construct(private readonly MiniAppStatusService $statuses) {}

    public function index(Request $request): JsonResponse
    {
        $apps = MiniApp::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $apps
                ->map(fn (MiniApp $app) => (new MiniAppResource($app))->resolve($request))
                ->all(),
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $apps = MiniApp::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $this->statuses->forUser($request->user(), $apps),
            'meta' => [
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * The member's own "Jump back in" row, as the launcher renders it.
     */
    public function recent(Request $request, RecentAppService $recent): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.RecentAppService::MAX_RECENT],
        ]);

        $apps = $recent->apps($request->user(), (int) ($validated['limit'] ?? 6));

        return response()->json([
            'data' => $apps
                ->map(fn (MiniApp $app) => (new MiniAppResource($app))->resolve($request))
                ->all(),
        ]);
    }

    /**
     * Notes that the member opened one app, so the next device they sign in on
     * already knows what they came for.
     */
    public function launch(Request $request, string $app, RecentAppService $recent): JsonResponse
    {
        $slug = strtolower(trim($app));

        $known = MiniApp::query()
            ->where('is_active', true)
            ->where('slug', $slug)
            ->exists();

        if (! $known) {
            return response()->json([
                'message' => "Mini app [{$slug}] is not a launched tile.",
            ], 422);
        }

        $recent->record($request->user(), $slug);

        return response()->json([
            'data' => [
                'slug' => $slug,
                'launched_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
