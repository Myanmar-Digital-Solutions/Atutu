<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserSearchController extends Controller
{
    public function __invoke(Request $request, UserPrivacyService $privacy): JsonResponse
    {
        $request->validate(['q' => ['required', 'string', 'min:2', 'max:40']]);

        $query = trim($request->string('q')->toString());
        $me = $request->user();

        $looksLikePhone = ! str_starts_with($query, '@')
            && preg_match('/^\+?[\d\s\-()]{7,40}$/', $query) === 1;

        $base = User::query()
            ->whereKeyNot($me->id)
            ->whereNull('deactivated_at')
            ->where('discoverable', true)
            ->whereNotIn('id', $privacy->blockedUserIds($me));

        if ($looksLikePhone) {
            $user = $base->byPhone($query)->orderBy('id')->first();
        } else {
            $usernameIndex = BlindIndex::username($query);
            $nameIndex = BlindIndex::name($query);

            $user = $base
                ->where(function ($builder) use ($usernameIndex, $nameIndex): void {
                    $builder->where('username_index', $usernameIndex)
                        ->orWhere('name_index', $nameIndex);
                })
                ->orderBy('id')
                ->first();
        }

        abort_if($user === null, 404, 'No Atutu user found for that phone number or username.');

        return response()->json(
            (new UserResource($user))->resolve($request),
        );
    }
}
