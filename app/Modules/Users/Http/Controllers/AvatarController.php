<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AvatarController extends Controller
{
    public function store(Request $request, AuditLogger $audit, AvatarStorage $avatars): JsonResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = $request->user();

        $avatars->delete($user->avatar_url);

        $user->forceFill([
            'avatar_url' => $avatars->store($request->file('avatar')),
        ])->save();

        $audit->log('avatar.updated', $user, $user);

        return response()->json(
            (new UserResource($user->refresh()))->resolve($request),
        );
    }

    public function destroy(Request $request, AuditLogger $audit, AvatarStorage $avatars): JsonResponse
    {
        $user = $request->user();

        $avatars->delete($user->avatar_url);
        $user->forceFill(['avatar_url' => null])->save();

        $audit->log('avatar.removed', $user, $user);

        return response()->json(['ok' => true]);
    }
}
