<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Auth\Services\MobileTokenService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $currentId = $current instanceof PersonalAccessToken ? $current->getKey() : null;

        $sessions = $request->user()
            ->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            // Refresh tokens share a row per session; list only the access token.
            ->filter(fn (PersonalAccessToken $token) => $token->can(MobileTokenService::ABILITY_MOBILE))
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'last_used_at' => optional($token->last_used_at)->toIso8601String(),
                'created_at' => optional($token->created_at)->toIso8601String(),
                'expires_at' => optional($token->expires_at)->toIso8601String(),
                'is_current' => $token->getKey() === $currentId,
            ])
            ->values();

        return response()->json(['data' => $sessions]);
    }

    public function destroy(
        Request $request,
        int $token,
        MobileTokenService $tokens,
        AuditLogger $audit,
    ): JsonResponse {
        $current = $request->user()->currentAccessToken();
        $target = $request->user()->tokens()->whereKey($token)->first();

        abort_if($target === null, 404, 'Session not found.');

        $revoked = $tokens->revokeSession($target);

        $audit->log('session.revoked', $request->user(), null, [
            'session_id' => $token,
            'current' => $current instanceof PersonalAccessToken && $current->getKey() === $token,
            'revoked' => $revoked,
        ]);

        return response()->json(['ok' => true]);
    }

    public function destroyOthers(Request $request, AuditLogger $audit): JsonResponse
    {
        $current = $request->user()->currentAccessToken();
        $sessionId = $current instanceof PersonalAccessToken ? $current->session_id : null;

        // Keep the whole current session (access + refresh), not just the token
        // that happened to authenticate this request.
        $keepIds = $request->user()
            ->tokens()
            ->when(
                is_string($sessionId) && $sessionId !== '',
                fn ($query) => $query->where('session_id', $sessionId),
                fn ($query) => $current !== null && $current instanceof PersonalAccessToken
                    ? $query->whereKey($current->getKey())
                    : $query->whereRaw('1 = 0'),
            )
            ->pluck('id');

        $revoked = $keepIds->isEmpty()
            ? $request->user()->tokens()->delete()
            : $request->user()->tokens()->whereNotIn('id', $keepIds->all())->delete();

        $audit->log('session.revoked_others', $request->user(), null, [
            'revoked' => $revoked,
        ]);

        return response()->json(['ok' => true, 'revoked' => $revoked]);
    }
}
