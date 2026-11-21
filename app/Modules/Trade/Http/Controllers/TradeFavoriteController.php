<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeFavoriteResource;
use App\Modules\Trade\Services\FavoritesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeFavoriteController extends Controller
{
    public function __construct(private readonly FavoritesService $favorites) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(['product', 'listing', 'organization'])],
        ]);

        $paginator = $this->favorites->paginate($request->user(), $validated['type'] ?? null);

        return response()->json([
            'data' => TradeFavoriteResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(['product', 'listing', 'organization'])],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->favorites->toggle($request->user(), $validated['type'], (int) $validated['id']),
        ]);
    }
}
