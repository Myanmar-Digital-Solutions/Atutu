<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_review_and_revoke_their_sessions(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('Pixel 8')->plainTextToken;
        $user->createToken('Old tablet')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$current)
            ->getJson('/api/me/sessions')
            ->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertTrue(collect($response->json('data'))->firstWhere('is_current', true) !== null);

        $this->withHeader('Authorization', 'Bearer '.$current)
            ->deleteJson('/api/me/sessions')
            ->assertOk()
            ->assertJsonPath('revoked', 1);

        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_revoking_another_session_does_not_end_the_current_one(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('Current');
        $other = $user->createToken('Other');

        $this->withHeader('Authorization', 'Bearer '.$current->plainTextToken)
            ->deleteJson('/api/me/sessions/'.$other->accessToken->id)
            ->assertOk();

        $this->assertSame(1, $user->tokens()->count());

        $this->withHeader('Authorization', 'Bearer '.$current->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_tokens_are_prefixed_and_store_device_metadata(): void
    {
        $sms = new \Tests\Support\FakeSmsSender;
        $this->app->instance(\App\Modules\Integrations\Sms\Contracts\SmsSender::class, $sms);

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();
        $code = $sms->lastCode();

        $response = $this->withHeader('User-Agent', 'AtutuTest/1.0')
            ->postJson('/api/auth/otp/verify', [
                'phone' => '+959100000001',
                'code' => $code,
                'device_name' => 'Pixel 8',
                'platform' => 'android',
            ])
            ->assertOk();

        $token = $response->json('token');
        $this->assertStringContainsString('atutu_', $token);
        $this->assertNotNull($response->json('expires_at'));

        $stored = User::sole()->tokens()->first();
        $this->assertSame('AtutuTest/1.0', $stored->user_agent);
        $this->assertSame('Pixel 8', $stored->name);
        $this->assertNotNull($stored->expires_at);
    }
}
