<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class MobileApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const FIXED_CODE = '654321';

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function login(string $phone = '+959111000001'): array
    {
        config(['atutu.otp.fixed_code' => self::FIXED_CODE]);

        $response = $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => self::FIXED_CODE,
            'device_name' => 'Security Test Phone',
            'platform' => 'android',
        ])->assertOk();

        return [
            $response->json('token'),
            $response->json('refresh_token'),
            (int) $response->json('user.id'),
        ];
    }

    private function forgetGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_login_returns_a_paired_access_and_refresh_token(): void
    {
        [$access, $refresh, $userId] = $this->login();

        $this->assertNotEmpty($access);
        $this->assertNotEmpty($refresh);
        $this->assertNotSame($access, $refresh);

        $user = User::query()->findOrFail($userId);
        $this->assertSame(2, $user->tokens()->count());

        $accessToken = PersonalAccessToken::findToken($access);
        $refreshToken = PersonalAccessToken::findToken($refresh);

        $this->assertNotNull($accessToken);
        $this->assertNotNull($refreshToken);
        $this->assertTrue($accessToken->can('mobile'));
        $this->assertFalse($accessToken->can('refresh'));
        $this->assertTrue($refreshToken->can('refresh'));
        $this->assertFalse($refreshToken->can('mobile'));
        $this->assertSame($accessToken->session_id, $refreshToken->session_id);
    }

    public function test_login_advertises_token_lifetimes(): void
    {
        config([
            'atutu.otp.fixed_code' => self::FIXED_CODE,
            'atutu.auth.access_token_ttl' => 60,
            'atutu.auth.refresh_token_ttl' => 120,
        ]);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959111000001',
            'code' => self::FIXED_CODE,
        ])
            ->assertOk()
            ->assertJsonStructure(['token', 'access_token', 'refresh_token', 'token_type', 'expires_at', 'refresh_expires_at'])
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('expires_in', 3600)
            ->assertJsonPath('refresh_expires_in', 7200);
    }

    public function test_refresh_token_cannot_call_mobile_endpoints_on_either_surface(): void
    {
        [, $refresh] = $this->login();

        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->getJson('/api/me')
            ->assertForbidden();

        $this->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    public function test_access_token_cannot_mint_new_tokens(): void
    {
        [$access] = $this->login();

        $this->withHeader('Authorization', 'Bearer '.$access)
            ->postJson('/api/auth/refresh')
            ->assertForbidden();

        $this->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$access)
            ->postJson('/api/v1/auth/refresh')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    public function test_refresh_rotates_the_session_and_revokes_the_old_pair(): void
    {
        [$access, $refresh] = $this->login();

        $response = $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->postJson('/api/auth/refresh')
            ->assertOk();

        $newAccess = $response->json('token');
        $newRefresh = $response->json('refresh_token');

        $this->assertNotEmpty($newAccess);
        $this->assertNotEmpty($newRefresh);
        $this->assertNotSame($access, $newAccess);
        $this->assertNotSame($refresh, $newRefresh);

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$newAccess)
            ->getJson('/api/me')
            ->assertOk();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$access)
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized();
    }

    public function test_refresh_works_on_the_versioned_surface_and_returns_an_envelope(): void
    {
        [, $refresh] = $this->login();

        $this->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['token', 'access_token', 'refresh_token', 'expires_in', 'refresh_expires_in'],
            ]);
    }

    public function test_logout_revokes_the_access_and_refresh_token_pair(): void
    {
        [$access, $refresh] = $this->login();

        $this->withHeader('Authorization', 'Bearer '.$access)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$access)
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->postJson('/api/auth/refresh')
            ->assertUnauthorized();
    }

    public function test_refresh_token_can_logout_its_session_without_an_access_token(): void
    {
        [$access, $refresh, $userId] = $this->login();

        $this->withHeader('Authorization', 'Bearer '.$refresh)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->assertSame(0, User::query()->findOrFail($userId)->tokens()->count());

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$access)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_logout_keeps_other_sessions_signed_in(): void
    {
        [$firstAccess] = $this->login();

        $this->forgetGuards();
        [$secondAccess] = $this->login();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$firstAccess)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$secondAccess)
            ->getJson('/api/me')
            ->assertOk();
    }

    public function test_session_list_hides_refresh_tokens(): void
    {
        [$access] = $this->login();

        $this->withHeader('Authorization', 'Bearer '.$access)
            ->getJson('/api/me/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
