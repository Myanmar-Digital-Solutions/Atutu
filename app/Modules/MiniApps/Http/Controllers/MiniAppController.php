<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\MiniAppResource;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Services\MiniAppStatusService;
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
}
