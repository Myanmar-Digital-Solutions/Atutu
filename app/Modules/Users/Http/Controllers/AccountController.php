<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    public function deactivate(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();

        $user->forceFill(['deactivated_at' => now()])->save();
        $user->tokens()->delete();

        $audit->log('account.deactivated', $user, $user);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->deviceTokens()->delete();
            $user->contacts()->delete();
            $user->blockedUsers()->detach();
            $user->blockedByUsers()->detach();
            $user->conversations()->detach();

            $user->forceFill([
                'name' => 'Deleted account',
                'username' => null,
                'email' => null,
                'password' => null,
                'avatar_url' => null,
                'phone' => $this->anonymousPhone(),
                'discoverable' => false,
                'deleted_at' => now(),
            ])->save();
        });

        $audit->log('account.deleted', $user, null);

        return response()->json(['ok' => true]);
    }

    private function anonymousPhone(): string
    {
        do {
            $phone = '+099'.str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
        } while (User::withTrashed()->byPhone($phone)->exists());

        return $phone;
    }
}
