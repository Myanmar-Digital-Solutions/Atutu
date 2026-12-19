<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthPinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->flushRateLimits();
    }

    private function flushRateLimits(): void
    {
        // Rate limiter hits ride the cache.limiter store (not the default
        // store), so flushing the default store alone leaves the throttle
        // buckets hot and masks the account lockout under test.
        Cache::store((string) config('cache.limiter'))->flush();
    }

    public function test_pin_login_issues_a_session_for_a_provisioned_account(): void
    {
        $user = User::factory()->create([
            'phone' => '+95911000001',
            'pin_hash' => Hash::make('123456'),
        ]);

        $response = $this->postJson('/api/auth/pin/login', [
            'phone' => '0911000001',
            'pin' => '123456',
        ])
            ->assertOk()
            ->assertJsonPath('is_new', false)
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['token', 'refresh_token', 'expires_in']);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'mobile',
        ]);

        // A wrong PIN is a uniform 401 whether or not the account exists.
        $this->flushRateLimits();
        $this->postJson('/api/auth/pin/login', [
            'phone' => '0911000001',
            'pin' => '654321',
        ])->assertStatus(401);

        $this->flushRateLimits();
        $this->postJson('/api/auth/pin/login', [
            'phone' => '0999999999',
            'pin' => '123456',
        ])->assertStatus(401);
    }

    public function test_wrong_pin_locks_the_account_after_five_failures(): void
    {
        $user = User::factory()->create([
            'phone' => '+95911000002',
            'pin_hash' => Hash::make('123456'),
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->flushRateLimits();
            $this->postJson('/api/auth/pin/login', [
                'phone' => '0911000002',
                'pin' => '000000',
            ])->assertStatus(401);
        }

        $user->refresh();
        $this->assertSame(5, (int) $user->pin_failed_attempts);
        $this->assertNotNull($user->pin_locked_until);

        // Even the correct PIN is refused while the lockout holds.
        $this->flushRateLimits();
        $this->postJson('/api/auth/pin/login', [
            'phone' => '0911000002',
            'pin' => '123456',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed attempts. Try again later.');
    }

    public function test_lockout_follows_the_configured_threshold_and_window(): void
    {
        config()->set('atutu.limits.pin_login', 2);
        config()->set('atutu.limits.pin_login_window', 7);

        $user = User::factory()->create([
            'phone' => '+95911000003',
            'pin_hash' => Hash::make('123456'),
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->flushRateLimits();
            $this->postJson('/api/auth/pin/login', [
                'phone' => '0911000003',
                'pin' => '000000',
            ])->assertStatus(401);
        }

        $user->refresh();
        $this->assertSame(2, (int) $user->pin_failed_attempts);
        $this->assertNotNull($user->pin_locked_until);
        $this->assertEqualsWithDelta(
            now()->addMinutes(7)->getTimestamp(),
            $user->pin_locked_until->getTimestamp(),
            5,
        );
    }

    public function test_pin_login_requires_an_existing_pin(): void
    {
        User::factory()->create(['phone' => '+95911000003']);

        $this->postJson('/api/auth/pin/login', [
            'phone' => '0911000003',
            'pin' => '123456',
        ])->assertStatus(401);

        $this->postJson('/api/auth/pin/login', ['phone' => '09110000003', 'pin' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pin');
    }

    public function test_pin_can_be_set_and_removed_while_signed_in(): void
    {
        $user = User::factory()->create(['phone' => '+95911000004']);

        Sanctum::actingAs($user);

        $this->postJson('/api/auth/pin', ['pin' => '2468'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertTrue(Hash::check('2468', $user->refresh()->pin_hash));

        $this->deleteJson('/api/auth/pin')->assertOk();

        $this->assertNull($user->refresh()->pin_hash);

        $this->flushRateLimits();
        $this->postJson('/api/auth/pin/login', [
            'phone' => '0911000004',
            'pin' => '2468',
        ])->assertStatus(401);
    }

    public function test_banned_and_deactivated_accounts_cannot_pin_login(): void
    {
        $banned = User::factory()->create([
            'phone' => '+95911000005',
            'pin_hash' => Hash::make('123456'),
            'banned_at' => now(),
        ]);
        $deactivated = User::factory()->create([
            'phone' => '+95911000006',
            'pin_hash' => Hash::make('123456'),
            'deactivated_at' => now(),
        ]);

        $this->postJson('/api/auth/pin/login', [
            'phone' => $banned->phone,
            'pin' => '123456',
        ])->assertStatus(403);

        $this->flushRateLimits();
        $this->postJson('/api/auth/pin/login', [
            'phone' => $deactivated->phone,
            'pin' => '123456',
        ])->assertStatus(403);
    }
}
