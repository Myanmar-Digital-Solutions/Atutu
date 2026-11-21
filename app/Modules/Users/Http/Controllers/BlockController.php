<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BlockController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $blocked = $request->user()
            ->blockedUsers()
            ->orderBy('users.id')
            ->get();

        return response()->json([
            'data' => UserResource::collection($blocked)->resolve($request),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        abort_if((int) $validated['user_id'] === $request->user()->id, 422, 'You cannot block yourself.');

        $target = User::findOrFail($validated['user_id']);

        $request->user()->blockedUsers()->syncWithoutDetaching([$target->id]);

        $audit->log('user.blocked', $request->user(), $target);

        return response()->json(
            (new UserResource($target))->resolve($request),
            201,
        );
    }

    public function destroy(Request $request, int $user, AuditLogger $audit): JsonResponse
    {
        $target = $request->user()->blockedUsers()->whereKey($user)->first();

        abort_if($target === null, 404, 'This user is not in your blocked list.');

        $request->user()->blockedUsers()->detach($target->id);

        $audit->log('user.unblocked', $request->user(), $target);

        return response()->json(['ok' => true]);
    }
}
