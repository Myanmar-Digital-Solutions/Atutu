<?php

namespace App\Modules\Auth\Services;

use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class MobileTokenService
{
    public const ABILITY_MOBILE = 'mobile';

    public const ABILITY_REFRESH = 'refresh';

    /**
     * Issue an access/refresh token pair for a mobile session.
     *
     * Both tokens share a session id so a logout or rotation can revoke the
     * whole pair instead of leaving a usable token behind.
     *
     * @return array<string, mixed>
     */
    public function issue(
        User $user,
        Request $request,
        ?string $deviceName = null,
        ?string $sessionId = null,
    ): array {
        $deviceName = trim((string) $deviceName) !== ''
            ? trim((string) $deviceName)
            : ($request->string('device_name')->trim()->toString()
                ?: $request->string('device_id')->trim()->toString()
                ?: 'mobile');

        $sessionId = $sessionId ?: (string) Str::uuid();
        $accessTtl = $this->accessTtl();
        $refreshTtl = $this->refreshTtl();
        $accessExpiresAt = $this->expiryFromMinutes($accessTtl);
        $refreshExpiresAt = $this->expiryFromMinutes($refreshTtl);

        $access = $user->createToken($deviceName, [self::ABILITY_MOBILE], $accessExpiresAt);
        $this->stamp($access->accessToken, $request, $sessionId);

        $refresh = $user->createToken($deviceName, [self::ABILITY_REFRESH], $refreshExpiresAt);
        $this->stamp($refresh->accessToken, $request, $sessionId);

        return [
            'token' => $access->plainTextToken,
            'access_token' => $access->plainTextToken,
            'refresh_token' => $refresh->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in' => $this->seconds($accessTtl),
            'refresh_expires_in' => $this->seconds($refreshTtl),
            'expires_at' => $accessExpiresAt?->toIso8601String(),
            'refresh_expires_at' => $refreshExpiresAt?->toIso8601String(),
        ];
    }

    /**
     * Rotate a refresh token into a fresh access/refresh pair.
     *
     * The presented refresh token and every token in its session are deleted
     * inside the same transaction, so a replayed token fails closed.
     *
     * @return array<string, mixed>
     */
    public function rotate(PersonalAccessToken $refreshToken, Request $request): array
    {
        $user = $refreshToken->tokenable;

        if (! $user instanceof User) {
            throw new UnauthorizedHttpException('Bearer', 'Invalid refresh token.');
        }

        $sessionId = $refreshToken->session_id;
        $deviceName = $refreshToken->name;

        return DB::transaction(function () use ($refreshToken, $user, $request, $sessionId, $deviceName) {
            $consumed = PersonalAccessToken::query()
                ->whereKey($refreshToken->getKey())
                ->delete();

            if ($consumed === 0) {
                throw new UnauthorizedHttpException('Bearer', 'This refresh token has already been used.');
            }

            if (is_string($sessionId) && $sessionId !== '') {
                PersonalAccessToken::query()
                    ->where('tokenable_type', $refreshToken->tokenable_type)
                    ->where('tokenable_id', $refreshToken->tokenable_id)
                    ->where('session_id', $sessionId)
                    ->delete();
            }

            return $this->issue($user, $request, $deviceName, $sessionId);
        });
    }

    /**
     * Revoke the session a token belongs to, including its paired token.
     */
    public function revokeSession(PersonalAccessToken $token): int
    {
        $sessionId = $token->session_id;

        if (! is_string($sessionId) || $sessionId === '') {
            return (int) $token->delete();
        }

        return PersonalAccessToken::query()
            ->where('tokenable_type', $token->tokenable_type)
            ->where('tokenable_id', $token->tokenable_id)
            ->where('session_id', $sessionId)
            ->delete();
    }

    private function stamp(PersonalAccessToken $token, Request $request, string $sessionId): void
    {
        $token->forceFill([
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'session_id' => $sessionId,
        ])->save();
    }

    private function accessTtl(): int
    {
        return max(0, (int) config('atutu.auth.access_token_ttl', 720));
    }

    private function refreshTtl(): int
    {
        return max(1, (int) config('atutu.auth.refresh_token_ttl', 43200));
    }

    private function expiryFromMinutes(int $minutes): ?Carbon
    {
        return $minutes > 0 ? now()->addMinutes($minutes) : null;
    }

    private function seconds(int $minutes): ?int
    {
        return $minutes > 0 ? $minutes * 60 : null;
    }
}
