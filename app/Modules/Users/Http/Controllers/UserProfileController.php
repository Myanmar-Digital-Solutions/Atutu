<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserProfileController extends Controller
{
    public function __invoke(
        Request $request,
        string $user,
        UserPrivacyService $privacy,
    ): JsonResponse {
        $target = ctype_digit($user)
            ? User::query()->whereKey((int) $user)->first()
            : User::query()->byUsername($user)->first();

        abort_if($target === null || $target->isDeactivated(), 404, 'This account is not available.');

        $viewer = $request->user();
        $isBlocked = $viewer->hasBlocked($target->id);
        $isBlockedBy = $target->hasBlocked($viewer->id);

        $payload = (new UserResource($target))->resolve($request);

        return response()->json(array_merge($payload, [
            'is_blocked' => $isBlocked,
            'is_blocked_by' => $isBlockedBy,
            'can_message' => ! $isBlocked
                && ! $isBlockedBy
                && $privacy->canStartConversation($viewer, $target),
            'can_call' => ! $isBlocked
                && ! $isBlockedBy
                && $privacy->canCall($viewer, $target),
        ]));
    }
}
