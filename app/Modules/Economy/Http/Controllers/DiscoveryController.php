<?php

namespace App\Modules\Economy\Http\Controllers;

use App\Modules\Economy\Services\DiscoveryService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One search bar for the whole ecosystem: jobs, crews, professionals,
 * businesses, products, marketplace listings, courses, events, stays, tours,
 * wellness venues and artists.
 */
class DiscoveryController extends Controller
{
    public function __invoke(Request $request, DiscoveryService $discovery): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'types' => ['nullable', 'string', 'max:200'],
            'group' => ['nullable', Rule::in(array_keys(DiscoveryService::GROUPS))],
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));

        if ($term === '') {
            return response()->json([
                'data' => [
                    'groups' => [],
                    'total' => 0,
                    'types' => [],
                    'term' => '',
                    'limit' => (int) ($validated['limit'] ?? config('atutu.economy.discover_limit', 5)),
                ],
                'meta' => ['catalog' => $discovery->catalog()],
            ]);
        }

        $types = $discovery->resolveTypes(
            $validated['types'] ?? null,
            $validated['group'] ?? null,
        );

        $result = $discovery->search(
            $term,
            $types,
            (int) ($validated['limit'] ?? config('atutu.economy.discover_limit', 5)),
        );

        return response()->json([
            'data' => $result,
            'meta' => ['catalog' => $discovery->catalog()],
        ]);
    }
}
