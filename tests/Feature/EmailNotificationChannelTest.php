<?php

namespace Tests\Feature;

use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailNotificationChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_is_sent_when_the_channel_is_enabled_and_the_user_has_an_email(): void
    {
        config()->set('atutu.notifications.channels.mail.enabled', true);
        Mail::fake();

        $user = User::factory()->create(['email' => 'alice@example.com']);

        $notification = app(NotificationService::class)->notify(
            $user,
            'security.alert',
            'New login',
            'A new device signed in.',
        );

        $this->assertNotNull($notification);

        Mail::assertSent(NotificationMail::class, function (NotificationMail $mail) use ($user) {
            return $mail->hasTo($user->email)
                && $mail->notification->title === 'New login';
        });
    }

    public function test_mail_is_not_sent_by_default(): void
    {
        Mail::fake();

        $user = User::factory()->create(['email' => 'bob@example.com']);

        $notification = app(NotificationService::class)->notify(
            $user,
            'security.alert',
            'New login',
        );

        $this->assertNotNull($notification);
        Mail::assertNothingSent();
    }

    public function test_mail_is_skipped_when_the_user_has_no_email(): void
    {
        config()->set('atutu.notifications.channels.mail.enabled', true);
        Mail::fake();

        $user = User::factory()->create();

        $notification = app(NotificationService::class)->notify(
            $user,
            'security.alert',
            'New login',
        );

        $this->assertNotNull($notification);
        Mail::assertNothingSent();
    }

    public function test_only_allowlisted_types_are_mailed(): void
    {
        config()->set('atutu.notifications.channels.mail.enabled', true);
        config()->set('atutu.notifications.channels.mail.types', ['security.alert']);
        Mail::fake();

        $user = User::factory()->create(['email' => 'carol@example.com']);
        $service = app(NotificationService::class);

        $service->notify($user, 'marketing.promo', 'Flash sale');
        $service->notify($user, 'security.alert', 'New login');

        Mail::assertSent(NotificationMail::class, 1);
        Mail::assertSent(
            NotificationMail::class,
            fn (NotificationMail $mail) => $mail->notification->type === 'security.alert',
        );
    }

    public function test_a_mail_failure_does_not_break_the_in_app_notification(): void
    {
        config()->set('atutu.notifications.channels.mail.enabled', true);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));

        $user = User::factory()->create(['email' => 'dave@example.com']);

        $notification = app(NotificationService::class)->notify(
            $user,
            'security.alert',
            'New login',
        );

        $this->assertNotNull($notification);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $user->id,
            'type' => 'security.alert',
        ]);
    }
}
