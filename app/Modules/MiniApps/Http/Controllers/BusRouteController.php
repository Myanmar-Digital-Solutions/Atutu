<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Http\Resources\BusRouteDetailResource;
use App\Modules\MiniApps\Http\Resources\BusRouteResource;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusRouteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));
        $limit = (int) ($validated['limit'] ?? 200);
        $page = (int) ($validated['page'] ?? 1);

        $query = BusRoute::query()->active();

        if ($term !== '') {
            $query->search($term);
        }

        $total = (clone $query)->count();

        if ($term !== '') {
            $startsWith = BusRoute::escapeLike($term).'%';

            $query->orderByRaw(
                "case when line_number = ? then 0 when line_number like ? escape '!' then 1 else 2 end",
                [$term, $startsWith],
            );
        }

        $routes = $query
            ->orderBy('position')
            ->orderBy('id')
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'data' => $routes
                ->map(fn (BusRoute $route) => (new BusRouteResource($route))->resolve($request))
                ->all(),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'returned' => $routes->count(),
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }

    public function show(Request $request, BusRoute $route): JsonResponse
    {
        abort_unless($route->is_active, 404);

        $data = (new BusRouteDetailResource($route))->resolve($request);
        $data['variants'] = BusRoute::query()
            ->active()
            ->where('line_number', $route->line_number)
            ->where('id', '<>', $route->id)
            ->ordered()
            ->get()
            ->map(fn (BusRoute $variant) => [
                'id' => $variant->id,
                'origin' => $variant->origin,
                'destination' => $variant->destination,
                'position' => $variant->position,
            ])
            ->all();

        return response()->json(['data' => $data]);
    }
}
