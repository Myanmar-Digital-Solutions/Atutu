<?php

namespace Tests\Feature;

use App\Modules\Auth\Mail\PortalPasswordResetMail;
use App\Modules\Auth\Models\PortalPasswordResetToken;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortalPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create([
            'email' => 'admin@atutu.test',
            'password' => 'old-password',
        ]);
    }

    private function merchantOwner(): User
    {
        $owner = User::factory()->create([
            'email' => 'owner@atutu.test',
            'password' => 'old-password',
        ]);

        MarketMerchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.Str::lower(Str::random(5)),
            'status' => MarketMerchant::STATUS_APPROVED,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ]);

        return $owner;
    }

    public function test_admin_forgot_password_page_renders(): void
    {
        $this->get('/admin/forgot-password')
            ->assertOk()
            ->assertSee('Reset password');
    }

    public function test_admin_receives_a_reset_link_and_can_set_a_new_password(): void
    {
        Mail::fake();
        $user = $this->admin();

        $this->post('/admin/forgot-password', ['email' => 'admin@atutu.test'])
            ->assertSessionHas('status');

        $url = null;
        Mail::assertSent(PortalPasswordResetMail::class, function (PortalPasswordResetMail $mail) use (&$url) {
            $url = $mail->resetUrl;

            return $mail->hasTo('admin@atutu.test');
        });

        $this->assertNotNull($url);
        $this->assertDatabaseHas('portal_password_reset_tokens', [
            'user_id' => $user->id,
            'portal' => 'admin',
        ]);

        $this->post($url, [
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertRedirect(route('admin.login'));

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertDatabaseMissing('portal_password_reset_tokens', ['user_id' => $user->id]);
    }

    public function test_reset_links_are_single_use(): void
    {
        Mail::fake();
        $this->admin();

        $this->post('/admin/forgot-password', ['email' => 'admin@atutu.test']);

        $url = null;
        Mail::assertSent(PortalPasswordResetMail::class, function (PortalPasswordResetMail $mail) use (&$url) {
            $url = $mail->resetUrl;

            return true;
        });

        $payload = ['password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->post($url, $payload)->assertRedirect(route('admin.login'));
        $this->post($url, $payload)->assertSessionHasErrors('token');
    }

    public function test_expired_reset_tokens_are_rejected(): void
    {
        $user = $this->admin();
        $token = Str::random(64);

        PortalPasswordResetToken::query()->create([
            'user_id' => $user->id,
            'portal' => 'admin',
            'token_hash' => Hash::make($token),
            'created_at' => now()->subMinutes(61),
        ]);

        $this->post(route('admin.password.update', ['user' => $user->id, 'token' => $token]), [
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasErrors('token');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_non_admin_email_never_receives_a_reset_link(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'member@atutu.test', 'password' => 'secret-pass']);

        $this->post('/admin/forgot-password', ['email' => 'member@atutu.test'])
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    public function test_merchant_owner_receives_a_reset_link_and_can_reset(): void
    {
        Mail::fake();
        $owner = $this->merchantOwner();

        $this->post('/merchant/forgot-password', ['email' => 'owner@atutu.test'])
            ->assertSessionHas('status');

        $url = null;
        Mail::assertSent(PortalPasswordResetMail::class, function (PortalPasswordResetMail $mail) use (&$url) {
            $url = $mail->resetUrl;

            return $mail->hasTo('owner@atutu.test');
        });

        $this->post($url, [
            'password' => 'merchant-pass',
            'password_confirmation' => 'merchant-pass',
        ])->assertRedirect(route('merchant.login'));

        $this->assertTrue(Hash::check('merchant-pass', $owner->fresh()->password));
    }

    public function test_non_merchant_email_never_receives_a_reset_link(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'plain@atutu.test', 'password' => 'secret-pass']);

        $this->post('/merchant/forgot-password', ['email' => 'plain@atutu.test'])
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    public function test_password_validation_is_enforced(): void
    {
        $user = $this->admin();
        $token = Str::random(64);

        PortalPasswordResetToken::query()->create([
            'user_id' => $user->id,
            'portal' => 'admin',
            'token_hash' => Hash::make($token),
            'created_at' => now(),
        ]);

        $url = route('admin.password.update', ['user' => $user->id, 'token' => $token]);

        $this->post($url, ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');

        $this->post($url, ['password' => 'long-enough', 'password_confirmation' => 'different'])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_banned_admins_do_not_receive_reset_links(): void
    {
        Mail::fake();
        User::factory()->admin()->banned()->create([
            'email' => 'banned-admin@atutu.test',
            'password' => 'old-password',
        ]);

        $this->post('/admin/forgot-password', ['email' => 'banned-admin@atutu.test'])
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }
}
