<?php

namespace Tests\Feature;

use App\Modules\Settings\Mail\TestMail;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\MailDiagnostics;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Shared\Mail\ApplyGlobalReplyTo;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class MailBackendTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create([
            'name' => 'Admin',
            'email' => 'admin@atutu.test',
            'password' => 'correct-horse',
        ]);
    }

    public function test_legacy_encryption_values_map_to_supported_smtp_schemes(): void
    {
        Setting::create(['key' => 'mail.scheme', 'group' => 'mail', 'value' => json_encode('tls')]);
        app(SettingsRepository::class)->flush();

        app(SettingsConfigurator::class)->apply();

        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
    }

    public function test_global_reply_to_is_applied_to_outgoing_messages(): void
    {
        config()->set('mail.reply_to', ['address' => 'support@atutu.test', 'name' => 'Atutu Support']);

        $message = new Email;

        (new ApplyGlobalReplyTo)->handle(new MessageSending($message));

        $this->assertCount(1, $message->getReplyTo());
        $this->assertSame('support@atutu.test', $message->getReplyTo()[0]->getAddress());
        $this->assertSame('Atutu Support', $message->getReplyTo()[0]->getName());
    }

    public function test_global_reply_to_does_not_override_a_mailable_address(): void
    {
        config()->set('mail.reply_to', ['address' => 'support@atutu.test', 'name' => '']);

        $message = new Email;
        $message->addReplyTo('billing@atutu.test');

        (new ApplyGlobalReplyTo)->handle(new MessageSending($message));

        $this->assertCount(1, $message->getReplyTo());
        $this->assertSame('billing@atutu.test', $message->getReplyTo()[0]->getAddress());
    }

    public function test_admin_can_send_a_test_email(): void
    {
        Mail::fake();

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail.test'), ['recipient' => 'ops@atutu.test'])
            ->assertRedirect(route('admin.settings.show', 'mail'))
            ->assertSessionHas('status');

        Mail::assertSent(TestMail::class, fn (TestMail $mail) => $mail->hasTo('ops@atutu.test'));

        $lastTest = app(MailDiagnostics::class)->lastTest();

        $this->assertNotNull($lastTest);
        $this->assertTrue($lastTest['ok']);
        $this->assertSame('ops@atutu.test', $lastTest['recipient']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.mail.test']);
    }

    public function test_test_email_transport_failure_is_reported(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('535 authentication failed'));

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail.test'), ['recipient' => 'ops@atutu.test'])
            ->assertRedirect(route('admin.settings.show', 'mail'))
            ->assertSessionHasErrors('recipient');

        $lastTest = app(MailDiagnostics::class)->lastTest();

        $this->assertNotNull($lastTest);
        $this->assertFalse($lastTest['ok']);
        $this->assertStringContainsString('535 authentication failed', (string) $lastTest['error']);
    }

    public function test_test_email_requires_a_valid_recipient(): void
    {
        Mail::fake();

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail.test'), ['recipient' => 'not-an-email'])
            ->assertSessionHasErrors('recipient');

        Mail::assertNothingSent();
    }

    public function test_mail_test_command_sends_email(): void
    {
        Mail::fake();

        $this->artisan('mail:test', ['email' => 'ops@atutu.test'])->assertSuccessful();

        Mail::assertSent(TestMail::class, fn (TestMail $mail) => $mail->hasTo('ops@atutu.test'));
    }

    public function test_diagnostics_flag_missing_smtp_password(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp.host', 'smtp.gmail.com');
        config()->set('mail.mailers.smtp.username', 'sender@gmail.com');
        config()->set('mail.from.address', 'sender@gmail.com');

        $snapshot = app(MailDiagnostics::class)->snapshot();

        $this->assertFalse($snapshot['password_set']);
        $this->assertContains(
            'An SMTP username is set but no password is saved. Add the password under Transport.',
            array_column($snapshot['warnings'], 'message'),
        );
    }

    public function test_local_email_otp_returns_the_code_when_delivery_fails(): void
    {
        $this->app['env'] = 'local';
        config()->set('mail.default', 'smtp');
        config()->set('atutu.otp.email_login', true);

        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));

        User::factory()->create(['email' => 'owner@atutu.test']);

        $this->postJson('/api/auth/email-otp/request', ['email' => 'owner@atutu.test'])
            ->assertOk()
            ->assertJsonStructure(['expires_in', 'debug_code']);
    }
}
