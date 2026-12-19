<?php

namespace App\Modules\Economy\Http\Controllers;

use App\Modules\Economy\Services\IncomeService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The income universe: a member's earnings across every stream, the public
 * high-earner leaderboard, and the opt-in income profile.
 */
class IncomeController extends Controller
{
    public function summary(Request $request, IncomeService $income): JsonResponse
    {
        return response()->json(['data' => $income->summary($request->user())]);
    }

    public function leaderboard(Request $request, IncomeService $income): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', Rule::in(['30d', '90d', '12m', 'all'])],
            'category' => ['nullable', Rule::in($income->categoryKeys())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $result = $income->leaderboard(
            $request->user(),
            $validated['period'] ?? '12m',
            $validated['category'] ?? null,
            isset($validated['limit']) ? (int) $validated['limit'] : null,
        );

        return response()->json([
            'data' => $result['entries'],
            'meta' => [
                'me' => $result['me'],
                'period' => $result['period'],
                'category' => $result['category'],
                'limit' => $result['limit'],
                'catalog' => $income->catalog(),
            ],
        ]);
    }

    public function profile(Request $request, IncomeService $income): JsonResponse
    {
        return response()->json(['data' => $income->profile($request->user())]);
    }

    public function updateProfile(Request $request, IncomeService $income): JsonResponse
    {
        $validated = $request->validate([
            'headline' => ['sometimes', 'nullable', 'string', 'max:120'],
            'categories' => ['sometimes', 'nullable', 'array', 'max:'.count($income->categoryKeys())],
            'categories.*' => ['string', Rule::in($income->categoryKeys())],
            'is_public' => ['sometimes', 'boolean'],
            'show_amounts' => ['sometimes', 'boolean'],
            'monthly_goal' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);

        return response()->json([
            'data' => $income->updateProfile($request->user(), $validated),
            'message' => 'Income profile saved.',
        ]);
    }

    public function opportunities(Request $request, IncomeService $income): JsonResponse
    {
        return response()->json([
            'data' => $income->opportunities($request->user()),
            'meta' => ['catalog' => $income->catalog()],
        ]);
    }
}
