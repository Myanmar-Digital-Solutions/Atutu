<?php

namespace App\Modules\LostFound\Http\Controllers;

use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\LostFound\Services\LostFoundService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminLostFoundController extends Controller
{
    public function index(Request $request, LostFoundService $lostFound): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'type' => ['nullable', 'in:lost,found'],
            'category' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:80'],
            'reward_only' => ['nullable', 'boolean'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(
            $lostFound->adminPosts($request->user(), $validated),
        );
    }

    public function stats(LostFoundService $lostFound): JsonResponse
    {
        return response()->json([
            'stats' => $lostFound->adminOverview(),
        ]);
    }

    public function claims(Request $request, LostFoundService $lostFound): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'post_id' => ['nullable', 'integer', 'min:1'],
            'claimant_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:80'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(
            $lostFound->adminClaims($request->user(), $validated),
        );
    }

    public function cancelPost(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $cancelled = $lostFound->adminCancelPost(
            $request->user(),
            $post,
            $validated['reason'] ?? null,
        );

        return response()->json([
            'post' => $lostFound->presentPost($cancelled, $request->user()),
        ]);
    }

    public function resolve(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
    ): JsonResponse {
        $validated = $request->validate([
            'outcome' => ['required', 'in:release,refund'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $resolved = $lostFound->adminResolve(
            $request->user(),
            $claim,
            (string) $validated['outcome'],
            $validated['note'] ?? null,
        );

        return response()->json([
            'claim' => $lostFound->presentClaim($resolved, $request->user()),
        ]);
    }
}
