<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\AreaResource;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AreaController extends Controller
{
    public const CACHE_KEY = Area::CACHE_KEY;

    public function index(Request $request): JsonResponse
    {
        $areas = Area::hydrate(Cache::remember(
            self::CACHE_KEY,
            (int) config('atutu.cache.areas_ttl', 300),
            fn () => Area::query()
                ->active()
                ->withCount([
                    'businesses' => fn ($query) => $query->where('is_active', true),
                    'businesses as restaurant_count' => fn ($query) => $query
                        ->where('is_active', true)
                        ->where('category', Business::CATEGORY_RESTAURANT),
                ])
                ->orderBy('position')
                ->orderBy('name')
                ->get()
                ->map(fn (Area $area) => $area->getAttributes())
                ->values()
                ->all(),
        ));

        return response()->json([
            'data' => $areas
                ->map(fn (Area $area) => (new AreaResource($area))->resolve($request))
                ->all(),
        ]);
    }
}
