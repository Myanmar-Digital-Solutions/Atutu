<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Auth\Services\FirebaseIdTokenVerifier;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FirebaseOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sms.driver' => 'firebase',
            'services.firebase.project_id' => 'atutu-test',
            'services.firebase.api_key' => 'test-api-key',
        ]);
    }

    private function expectClaims(string $phone = '+959100000001'): void
    {
        $this->mock(FirebaseIdTokenVerifier::class, function ($mock) use ($phone) {
            $mock->shouldReceive('verify')
                ->once()
                ->andReturn([
                    'phone_number' => $phone,
                    'sub' => 'firebase-uid-1',
                    'firebase' => ['sign_in_provider' => 'phone'],
                ]);
        });
    }

    public function test_server_side_otp_request_is_rejected_when_firebase_is_enabled(): void
    {
        $this->postJson('/api/auth/otp/request', ['phone' => '09 555 000 111'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame(0, PhoneOtp::count());
    }

    public function test_firebase_verify_creates_the_account_and_returns_a_token(): void
    {
        $this->expectClaims();

        $response = $this->postJson('/api/auth/firebase/verify', [
            'id_token' => 'header.payload.signature',
            'device_name' => 'Atutu Web',
            'platform' => 'web',
        ]);

        $response->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.phone', '+959100000001');

        $token = $response->json('token');
        $this->assertNotEmpty($token);

        $user = User::sole();
        $this->assertSame('+959100000001', $user->phone);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_firebase_verify_signs_in_an_existing_user(): void
    {
        User::factory()->create(['phone' => '+959100000001']);
        $this->expectClaims();

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'header.payload.signature'])
            ->assertOk()
            ->assertJsonPath('is_new', false);

        $this->assertSame(1, User::count());
    }

    public function test_firebase_verify_normalizes_local_phone_numbers(): void
    {
        $this->expectClaims('09100000001');

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'header.payload.signature'])
            ->assertOk()
            ->assertJsonPath('user.phone', '+959100000001');
    }

    public function test_firebase_verify_is_rejected_when_the_driver_is_not_firebase(): void
    {
        config(['services.sms.driver' => 'log']);

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'header.payload.signature'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['id_token']);

        $this->assertSame(0, User::count());
    }

    public function test_invalid_firebase_token_is_rejected(): void
    {
        $this->mock(FirebaseIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('verify')
                ->once()
                ->andThrow(ValidationException::withMessages([
                    'id_token' => ['Firebase token signature is invalid.'],
                ]));
        });

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'bad.token.value'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['id_token']);

        $this->assertSame(0, User::count());
    }

    public function test_missing_id_token_is_rejected(): void
    {
        $this->postJson('/api/auth/firebase/verify', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['id_token']);
    }

    public function test_banned_account_cannot_sign_in_with_firebase(): void
    {
        User::factory()->create([
            'phone' => '+959100000001',
            'banned_at' => now(),
        ]);
        $this->expectClaims();

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'header.payload.signature'])
            ->assertStatus(403);
    }

    public function test_firebase_verify_respects_closed_registration(): void
    {
        config(['atutu.security.registration_enabled' => false]);
        $this->expectClaims();

        $this->postJson('/api/auth/firebase/verify', ['id_token' => 'header.payload.signature'])
            ->assertStatus(403);

        $this->assertSame(0, User::count());
    }

    public function test_client_config_advertises_firebase_when_enabled(): void
    {
        config([
            'services.firebase.auth_domain' => '',
            'services.firebase.app_id' => '1:123:web:abc',
            'services.firebase.messaging_sender_id' => '123',
        ]);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('otp_provider', 'firebase')
            ->assertJsonPath('firebase.apiKey', 'test-api-key')
            ->assertJsonPath('firebase.projectId', 'atutu-test')
            ->assertJsonPath('firebase.authDomain', 'atutu-test.firebaseapp.com')
            ->assertJsonPath('firebase.appId', '1:123:web:abc')
            ->assertJsonPath('default_country_code', '95')
            ->assertJsonPath('fallback_otp_enabled', false);
    }

    public function test_client_config_advertises_the_fallback_code_when_configured(): void
    {
        config(['atutu.otp.fallback_code' => '365377']);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('fallback_otp_enabled', true);
    }

    public function test_client_config_omits_an_app_id_that_is_not_a_web_app(): void
    {
        config(['services.firebase.app_id' => '1:40653514121:android:8cb61477c13cf933d76d58']);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('otp_provider', 'firebase')
            ->assertJsonMissingPath('firebase.appId');
    }

    public function test_client_config_falls_back_to_sms_without_firebase_credentials(): void
    {
        config(['services.firebase.api_key' => '']);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('otp_provider', 'sms')
            ->assertJsonPath('firebase', null);
    }

    public function test_admin_can_save_firebase_settings_from_the_sms_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.settings.show', 'sms'))
            ->assertOk()
            ->assertSee('Firebase Phone Authentication')
            ->assertSee('Project ID');

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'sms'), [
                'settings' => [
                    'driver' => 'firebase',
                    'firebase_api_key' => 'saved-api-key',
                    'firebase_auth_domain' => 'atutu.firebaseapp.com',
                    'firebase_project_id' => 'atutu-prod',
                    'firebase_app_id' => '1:999:web:saved',
                    'firebase_messaging_sender_id' => '999',
                    'default_country_code' => '95',
                    'otp_ttl' => 300,
                    'otp_resend_cooldown' => 60,
                    'otp_max_attempts' => 5,
                    'otp_message' => 'Your {app} verification code is {code}.',
                ],
            ])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);
        $this->assertSame('firebase', $settings->get('sms.driver'));
        $this->assertSame('atutu-prod', $settings->get('sms.firebase_project_id'));

        app(SettingsConfigurator::class)->apply();

        $this->assertSame('firebase', config('services.sms.driver'));
        $this->assertSame('saved-api-key', config('services.firebase.api_key'));
        $this->assertSame('atutu-prod', config('services.firebase.project_id'));
        $this->assertSame('1:999:web:saved', config('services.firebase.app_id'));
    }
}
