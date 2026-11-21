<?php

namespace Tests\Feature;

use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeSmsSender;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    public function test_deactivating_an_account_revokes_every_session(): void
    {
        $user = User::factory()->create();
        $token = $this->bearer($user);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/account/deactivate')
            ->assertOk();

        $this->assertNotNull($user->fresh()->deactivated_at);
        $this->assertSame(0, $user->tokens()->count());

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_logging_in_again_reactivates_a_deactivated_account(): void
    {
        $sms = new FakeSmsSender;
        $this->app->instance(SmsSender::class, $sms);

        $user = User::factory()->create([
            'phone' => '+959100000001',
            'deactivated_at' => now()->subDay(),
        ]);

        $this->postJson('/api/auth/otp/request', ['phone' => '+959100000001'])->assertOk();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+959100000001',
            'code' => $sms->lastCode(),
        ])->assertOk()->assertJsonPath('is_new', false);

        $this->assertNull($user->fresh()->deactivated_at);
    }

    public function test_deleting_an_account_soft_deletes_and_anonymizes_it(): void
    {
        $user = User::factory()->create(['phone' => '+959100000001']);
        $token = $this->bearer($user);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/account')
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSame(0, $user->tokens()->count());

        $deleted = User::withTrashed()->findOrFail($user->id);
        $this->assertSame('Deleted account', $deleted->name);
        $this->assertNull($deleted->username);
        $this->assertNotSame('+959100000001', $deleted->phone);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_deleted_accounts_do_not_appear_in_search(): void
    {
        $me = User::factory()->create();
        $peer = User::factory()->create(['phone' => '+959100000002', 'username' => 'gone']);

        $peer->forceFill([
            'name' => 'Deleted account',
            'username' => null,
            'phone' => '+099123456789',
            'deleted_at' => now(),
        ])->save();

        $this->actingAs($me, 'sanctum')
            ->getJson('/api/users/search?q=@gone')
            ->assertNotFound();
    }
}
