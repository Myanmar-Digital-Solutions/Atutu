<?php

namespace Tests\Feature;

use App\Modules\Auth\Mail\OtpMail;
use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeSmsSender;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private FakeSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sms = new FakeSmsSender;
        $this->app->instance(SmsSender::class, $this->sms);
    }

    private function requestCode(string $phone = '+959100000001'): string
    {
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();

        return $this->sms->lastCode();
    }

    public function test_request_otp_stores_a_hashed_code_and_sends_an_sms(): void
    {
        $response = $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001']);

        $response->assertOk()
            ->assertJsonPath('expires_in', 300)
            ->assertJsonMissingPath('debug_code');

        $otp = PhoneOtp::sole();
        $code = $this->sms->lastCode();

        $this->assertSame('+959100000001', $otp->phone);
        $this->assertNotSame($code, $otp->code_hash);
        $this->assertTrue(Hash::check($code, $otp->code_hash));
        $this->assertNull($otp->consumed_at);
        $this->assertSame('+959100000001', $this->sms->sent[0]['phone']);
    }

    public function test_request_otp_emails_a_copy_to_the_account_address(): void
    {
        Mail::fake();
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();

        $code = $this->sms->lastCode();
        $this->assertSame('+959100000001', $this->sms->sent[0]['phone']);

        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use ($code) {
            return $mail->hasTo('owner@example.com') && $mail->code === $code;
        });
    }

    public function test_request_otp_skips_email_without_an_account_address(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();

        Mail::assertNothingSent();
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_email_failure_does_not_block_sms_delivery(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();

        $this->assertCount(1, $this->sms->sent);
        $this->assertSame(1, PhoneOtp::count());
    }

    public function test_otp_request_is_rate_limited_during_the_cooldown(): void
    {
        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])
            ->assertStatus(429);

        $this->assertCount(1, PhoneOtp::all());
    }

    private function requestEmailCode(string $email = 'owner@example.com'): string
    {
        $code = (string) random_int(100000, 999999);

        PhoneOtp::create([
            'email' => $email,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(5),
        ]);

        return $code;
    }

    public function test_email_otp_request_sends_a_code_to_the_account_address(): void
    {
        Mail::fake();
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);

        $response = $this->postJson('/api/auth/email-otp/request', ['email' => 'Owner@Example.com']);

        $response->assertOk()
            ->assertJsonPath('expires_in', 300)
            ->assertJsonMissingPath('debug_code');

        $otp = PhoneOtp::sole();
        $this->assertSame('owner@example.com', $otp->email);

        Mail::assertSent(OtpMail::class, fn (OtpMail $mail) => $mail->code !== $otp->code_hash
            && Hash::check($mail->code, $otp->code_hash));
    }

    public function test_email_otp_request_rejects_unknown_addresses(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/email-otp/request', ['email' => 'nobody@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        Mail::assertNothingSent();
        $this->assertSame(0, PhoneOtp::count());
    }

    public function test_email_otp_verifies_and_signs_in_the_existing_account(): void
    {
        $user = User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);
        $code = $this->requestEmailCode();

        $response = $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'owner@example.com',
            'code' => $code,
        ]);

        $response->assertOk()
            ->assertJsonPath('is_new', false)
            ->assertJsonPath('user.id', $user->id);

        $this->assertNotNull(PhoneOtp::sole()->consumed_at);
    }

    public function test_email_otp_never_creates_an_account(): void
    {
        $code = $this->requestEmailCode('nobody@example.com');

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'nobody@example.com',
            'code' => $code,
        ])->assertUnprocessable();

        $this->assertSame(0, User::count());
    }

    public function test_email_registration_creates_an_account_with_the_requested_name(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/email-otp/request', [
            'email' => 'newcomer@example.com',
            'name' => 'Aung Kyaw',
        ])->assertOk();

        $code = '';
        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->assertSame('Aung Kyaw', PhoneOtp::sole()->name);

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'newcomer@example.com',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.name', 'Aung Kyaw')
            ->assertJsonPath('user.email', 'newcomer@example.com');

        $this->assertSame(1, User::count());
        $this->assertSame(0, PhoneOtp::whereNull('consumed_at')->count());
    }

    public function test_email_registration_accepts_the_fallback_code(): void
    {
        config(['atutu.otp.fallback_code' => '365377']);
        Mail::fake();

        $this->postJson('/api/auth/email-otp/request', [
            'email' => 'newcomer@example.com',
            'name' => 'Aung Kyaw',
        ])->assertOk();

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'newcomer@example.com',
            'code' => '365377',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.name', 'Aung Kyaw');

        $this->assertSame(1, User::count());
    }

    public function test_email_registration_name_is_ignored_for_existing_accounts(): void
    {
        Mail::fake();
        User::factory()->create([
            'phone' => '+959100000001',
            'email' => 'owner@example.com',
            'name' => 'Real Owner',
        ]);

        $this->postJson('/api/auth/email-otp/request', [
            'email' => 'owner@example.com',
            'name' => 'Impostor',
        ])->assertOk();

        $this->assertNull(PhoneOtp::sole()->name);

        $code = '';
        Mail::assertSent(OtpMail::class, function (OtpMail $mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'owner@example.com',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('is_new', false)
            ->assertJsonPath('user.name', 'Real Owner');

        $this->assertSame(1, User::count());
    }

    public function test_email_registration_is_rejected_when_registration_is_disabled(): void
    {
        config(['atutu.security.registration_enabled' => false]);
        Mail::fake();

        $this->postJson('/api/auth/email-otp/request', [
            'email' => 'newcomer@example.com',
            'name' => 'Aung Kyaw',
        ])->assertStatus(403);

        Mail::assertNothingSent();
        $this->assertSame(0, User::count());
    }

    public function test_email_registration_rejects_a_name_that_is_too_short(): void
    {
        $this->postJson('/api/auth/email-otp/request', [
            'email' => 'newcomer@example.com',
            'name' => 'A',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertSame(0, User::count());
    }

    public function test_email_otp_rejects_a_wrong_code(): void
    {
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);
        $this->requestEmailCode();

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'owner@example.com',
            'code' => '000000',
        ])->assertUnprocessable();

        $this->assertSame(1, PhoneOtp::sole()->attempts);
    }

    public function test_email_otp_can_be_disabled(): void
    {
        config(['atutu.otp.email_login' => false]);
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);

        $this->postJson('/api/auth/email-otp/request', ['email' => 'owner@example.com'])
            ->assertStatus(403);
    }

    public function test_auth_config_advertises_email_login(): void
    {
        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('email_otp_enabled', true);

        config(['atutu.otp.email_login' => false]);

        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('email_otp_enabled', false);
    }

    public function test_verify_creates_the_account_and_returns_a_token(): void
    {
        $code = $this->requestCode();

        $response = $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $code,
        ]);

        $response->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.phone', '+959100000001');

        $token = $response->json('token');
        $this->assertNotEmpty($token);

        $user = User::sole();
        $this->assertSame('+959100000001', $user->phone);

        $this->assertNotNull(PhoneOtp::sole()->consumed_at);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_verify_signs_in_an_existing_user(): void
    {
        $existing = User::factory()->create(['phone' => '+959100000001']);

        $code = $this->requestCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('is_new', false)
            ->assertJsonPath('user.id', $existing->id);

        $this->assertSame(1, User::count());
    }

    public function test_configured_fixed_code_signs_in_without_requesting_an_otp(): void
    {
        config(['atutu.otp.fixed_code' => '123456']);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => '123456',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true);

        $this->assertSame(0, PhoneOtp::count());
    }

    public function test_repeated_fixed_code_verification_reuses_the_same_account(): void
    {
        config(['atutu.otp.fixed_code' => '123456']);

        $payload = ['phone' => '+959100000001', 'code' => '123456'];

        $first = $this->postJson('/api/auth/otp/verify', $payload)->assertOk();
        $second = $this->postJson('/api/auth/otp/verify', $payload)->assertOk();

        $this->assertSame(
            $first->json('user.id'),
            $second->json('user.id'),
        );
        $this->assertTrue($second->json('is_new') === false);
        $this->assertSame(1, User::count());
    }

    public function test_fallback_code_signs_in_when_the_sms_is_not_received(): void
    {
        config(['atutu.otp.fallback_code' => '365377']);

        $delivered = $this->requestCode();

        $this->assertNotSame('365377', $delivered);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => '365377',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true);

        $this->assertSame(0, PhoneOtp::whereNull('consumed_at')->count());
    }

    public function test_fallback_code_signs_in_when_the_email_otp_is_not_received(): void
    {
        config(['atutu.otp.fallback_code' => '365377']);

        Mail::fake();
        User::factory()->create(['phone' => '+959100000001', 'email' => 'owner@example.com']);

        $this->postJson('/api/auth/email-otp/request', ['email' => 'owner@example.com'])->assertOk();

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'owner@example.com',
            'code' => '365377',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', false);

        $this->assertSame(0, PhoneOtp::whereNull('consumed_at')->count());
    }

    public function test_verify_rejects_a_wrong_code_and_counts_the_attempt(): void
    {
        $this->requestCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => '000000',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertSame(1, PhoneOtp::sole()->attempts);
    }

    public function test_verify_rejects_a_consumed_code(): void
    {
        $code = $this->requestCode();

        $payload = ['phone' => '+959100000001', 'code' => $code];

        $this->postJson('/api/auth/otp/verify', $payload)->assertOk();

        $this->postJson('/api/auth/otp/verify', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_verify_rejects_an_expired_code(): void
    {
        $code = $this->requestCode();

        PhoneOtp::sole()->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $code,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_verify_rejects_a_code_with_too_many_attempts(): void
    {
        $code = $this->requestCode();

        PhoneOtp::sole()->forceFill(['attempts' => 5])->save();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $code,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_phone_numbers_must_be_in_international_format(): void
    {
        $this->postJson('/api/auth/otp/request', ['phone' => 'not-a-phone'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame([], $this->sms->sent);
    }

    public function test_local_myanmar_numbers_are_normalized_to_e164(): void
    {
        $this->postJson('/api/auth/otp/request', ['phone' => '09 100 000 001'])->assertOk();

        $code = $this->sms->lastCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '09 100 000 001',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('user.phone', '+959100000001');

        $this->assertTrue(User::query()->byPhone('+959100000001')->exists());
    }

    public function test_authenticated_requests_refresh_last_seen(): void
    {
        $me = User::factory()->create(['last_seen_at' => now()->subHour()]);

        $this->actingAs($me, 'sanctum')
            ->getJson('/api/me')
            ->assertOk();

        $this->assertTrue($me->fresh()->last_seen_at->gt(now()->subMinute()));
    }

    public function test_protected_routes_require_a_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/conversations')->assertUnauthorized();
    }

    public function test_profile_can_be_updated_and_username_must_be_unique(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001', 'name' => null]);
        User::factory()->create(['phone' => '+959100000002', 'username' => 'taken']);

        $this->actingAs($me, 'sanctum')
            ->patchJson('/api/me', ['name' => 'Aung Aung', 'username' => 'AUNG'])
            ->assertOk()
            ->assertJsonPath('name', 'Aung Aung')
            ->assertJsonPath('username', 'aung');

        $this->actingAs($me, 'sanctum')
            ->patchJson('/api/me', ['username' => 'taken'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');
    }

    public function test_rich_profile_details_can_be_saved_and_cleared(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001']);

        $this->actingAs($me, 'sanctum')
            ->patchJson('/api/me', [
                'about' => '  Coffee, code and long walks.  ',
                'date_of_birth' => '1994-08-12',
                'gender' => User::GENDER_FEMALE,
                'location' => 'Yangon',
                'website' => 'https://example.com/me',
            ])
            ->assertOk()
            ->assertJsonPath('about', 'Coffee, code and long walks.')
            ->assertJsonPath('date_of_birth', '1994-08-12')
            ->assertJsonPath('gender', User::GENDER_FEMALE)
            ->assertJsonPath('location', 'Yangon')
            ->assertJsonPath('website', 'https://example.com/me');

        $this->assertSame('Female', $me->fresh()->genderLabel());

        $this->actingAs($me, 'sanctum')
            ->patchJson('/api/me', [
                'about' => null,
                'date_of_birth' => null,
                'gender' => null,
                'location' => null,
                'website' => null,
            ])
            ->assertOk()
            ->assertJsonPath('about', null)
            ->assertJsonPath('date_of_birth', null)
            ->assertJsonPath('gender', null)
            ->assertJsonPath('location', null)
            ->assertJsonPath('website', null);
    }

    public function test_rich_profile_details_are_validated(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me, 'sanctum')
            ->patchJson('/api/me', [
                'about' => str_repeat('a', 161),
                'date_of_birth' => now()->addDay()->toDateString(),
                'gender' => 'robot',
                'location' => str_repeat('b', 101),
                'website' => 'not-a-url',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'about',
                'date_of_birth',
                'gender',
                'location',
                'website',
            ]);
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $me = User::factory()->create();
        $token = $me->createToken('mobile')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->assertSame(0, $me->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }
}
