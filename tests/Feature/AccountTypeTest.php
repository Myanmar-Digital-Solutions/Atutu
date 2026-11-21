<?php

namespace Tests\Feature;

use App\Modules\Auth\Mail\OtpMail;
use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeSmsSender;
use Tests\TestCase;

class AccountTypeTest extends TestCase
{
    use RefreshDatabase;

    private FakeSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sms = new FakeSmsSender;
        $this->app->instance(SmsSender::class, $this->sms);
    }

    private function bearer(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function phoneCode(string $phone = '+959100000001'): string
    {
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();

        return $this->sms->lastCode();
    }

    public function test_new_phone_accounts_default_to_a_normal_profile(): void
    {
        $response = $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $this->phoneCode(),
        ]);

        $response->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.account_type', User::ACCOUNT_TYPE_NORMAL)
            ->assertJsonPath('user.account_type_label', 'Normal User');

        $this->assertSame(User::ACCOUNT_TYPE_NORMAL, User::sole()->account_type);
    }

    public function test_phone_registration_stores_the_declared_account_type(): void
    {
        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $this->phoneCode(),
            'account_type' => 'Creator',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.account_type', User::ACCOUNT_TYPE_CREATOR)
            ->assertJsonPath('user.account_type_label', 'Creator');

        $this->assertSame(User::ACCOUNT_TYPE_CREATOR, User::sole()->account_type);
    }

    public function test_signing_in_does_not_overwrite_an_existing_account_type(): void
    {
        User::factory()->create([
            'phone' => '+959100000001',
            'account_type' => User::ACCOUNT_TYPE_BUSINESS,
        ]);

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $this->phoneCode(),
            'account_type' => User::ACCOUNT_TYPE_STUDENT,
        ])
            ->assertOk()
            ->assertJsonPath('is_new', false)
            ->assertJsonPath('user.account_type', User::ACCOUNT_TYPE_BUSINESS);

        $this->assertSame(User::ACCOUNT_TYPE_BUSINESS, User::sole()->account_type);
    }

    public function test_email_registration_stores_the_declared_account_type(): void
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

        $this->postJson('/api/auth/email-otp/verify', [
            'email' => 'newcomer@example.com',
            'code' => $code,
            'account_type' => User::ACCOUNT_TYPE_STUDENT,
        ])
            ->assertOk()
            ->assertJsonPath('is_new', true)
            ->assertJsonPath('user.account_type', User::ACCOUNT_TYPE_STUDENT);

        $this->assertSame(User::ACCOUNT_TYPE_STUDENT, User::sole()->account_type);
    }

    public function test_registration_rejects_an_unknown_account_type(): void
    {
        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $this->phoneCode(),
            'account_type' => 'wizard',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_type');

        $this->assertSame(0, User::count());
        $this->assertSame(0, PhoneOtp::whereNotNull('consumed_at')->count());
    }

    public function test_profile_can_switch_the_account_type(): void
    {
        $user = User::factory()->create(['account_type' => User::ACCOUNT_TYPE_NORMAL]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($user))
            ->patchJson('/api/me', ['account_type' => 'professional'])
            ->assertOk()
            ->assertJsonPath('account_type', User::ACCOUNT_TYPE_PROFESSIONAL)
            ->assertJsonPath('account_type_label', 'Professional');

        $this->assertSame(User::ACCOUNT_TYPE_PROFESSIONAL, $user->fresh()->account_type);
    }

    public function test_profile_rejects_an_unknown_account_type(): void
    {
        $user = User::factory()->create(['account_type' => User::ACCOUNT_TYPE_NORMAL]);

        $this->withHeader('Authorization', 'Bearer '.$this->bearer($user))
            ->patchJson('/api/me', ['account_type' => 'wizard'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_type');

        $this->assertSame(User::ACCOUNT_TYPE_NORMAL, $user->fresh()->account_type);
    }

    public function test_auth_config_lists_the_available_account_types(): void
    {
        $this->getJson('/api/auth/config')
            ->assertOk()
            ->assertJsonPath('account_types.0.value', User::ACCOUNT_TYPE_NORMAL)
            ->assertJsonPath('account_types.0.label', 'Normal User')
            ->assertJsonCount(count(User::ACCOUNT_TYPES), 'account_types');
    }
}
