<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\PhoneOtp;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->admin()->create(array_merge([
            'name' => 'Admin',
            'email' => 'admin@atutu.test',
            'password' => 'correct-horse',
        ], $attributes));
    }

    public function test_guests_are_redirected_to_the_admin_login_page(): void
    {
        $this->get('/admin')->assertRedirect(route('admin.login'));
        $this->get('/admin/users')->assertRedirect(route('admin.login'));

        $this->get(route('admin.login'))->assertOk()->assertSee('Sign in');
    }

    public function test_non_admin_users_cannot_open_the_admin_area(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin')->assertForbidden();
        $this->actingAs($user)->get('/admin/users')->assertForbidden();
    }

    public function test_admin_can_log_in_with_email_and_password(): void
    {
        $admin = $this->admin();

        $this->post(route('admin.login.attempt'), [
            'email' => 'admin@atutu.test',
            'password' => 'correct-horse',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_login_rejects_wrong_credentials_and_banned_admins(): void
    {
        $this->admin();

        $this->post(route('admin.login.attempt'), [
            'email' => 'admin@atutu.test',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->admin(['email' => 'banned@atutu.test'])
            ->forceFill(['banned_at' => now()])
            ->save();

        $this->post(route('admin.login.attempt'), [
            'email' => 'banned@atutu.test',
            'password' => 'correct-horse',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_admin_can_browse_every_page(): void
    {
        $admin = $this->admin();
        $other = User::factory()->create(['name' => 'Regular User']);

        $conversation = Conversation::create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($admin->id, $other->id),
            'created_by' => $admin->id,
        ]);
        $conversation->participants()->attach([$admin->id, $other->id]);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $other->id,
            'body' => 'Hello from the test suite',
            'type' => 'text',
        ]);
        $conversation->forceFill([
            'last_message_id' => $message->id,
            'last_message_at' => now(),
        ])->save();

        Call::create([
            'conversation_id' => $conversation->id,
            'caller_id' => $other->id,
            'callee_id' => $admin->id,
            'status' => Call::STATUS_ENDED,
            'ended_reason' => 'completed',
            'answered_at' => now()->subMinute(),
            'ended_at' => now(),
        ]);

        PhoneOtp::create([
            'phone' => $other->phone,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.dashboard'))->assertOk()->assertSee('Live calls');
        $this->get(route('admin.users.index'))->assertOk()->assertSee('Regular User');
        $this->get(route('admin.users.index', ['q' => $other->phone]))->assertOk()->assertSee('Regular User');
        $this->get(route('admin.users.show', $other))->assertOk();
        $this->get(route('admin.conversations.index'))->assertOk()->assertSee('Regular User')->assertSee('Active today');
        $this->get(route('admin.conversations.index', ['type' => 'direct']))->assertOk()->assertSee('Regular User');
        $this->get(route('admin.conversations.index', ['type' => 'group']))->assertOk();
        $this->get(route('admin.conversations.index', ['filter' => 'pinned']))->assertOk();
        $this->get(route('admin.conversations.index', ['filter' => 'active']))->assertOk()->assertSee('Regular User');
        $this->get(route('admin.conversations.show', $conversation))->assertOk()->assertSee('Hello from the test suite');
        $this->get(route('admin.calls.index'))->assertOk()->assertSee('completed');
        $this->get(route('admin.otps.index'))->assertOk();
        $this->get(route('admin.otps.codes'))->assertOk()->assertSee($other->phone);
    }

    public function test_dashboard_graphs_platform_profit_per_day_week_and_month(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Profit for Atutu')
            ->assertSee('Nothing booked into platform revenue yet.');

        // The ledger migration opens the platform revenue account, and the graph
        // reads the net of the entries booked against it.
        $revenue = Wallet::query()->firstOrCreate(
            ['code' => WalletService::ACCOUNT_PLATFORM_REVENUE],
            [
                'type' => Wallet::TYPE_SYSTEM,
                'name' => 'Platform revenue',
                'balance' => 0,
                'currency' => 'ATT',
            ],
        );

        $revenue->balance = 20_000;
        $revenue->save();

        $entries = [
            [now(), WalletTransaction::TYPE_CREDIT, WalletTransaction::REASON_PLATFORM_FEE, 5_000],
            [now()->subDay(), WalletTransaction::TYPE_CREDIT, WalletTransaction::REASON_SUITE_PLAN, 3_000],
            [now(), WalletTransaction::TYPE_DEBIT, WalletTransaction::REASON_PLATFORM_FEE_REVERSAL, 1_000],
            [now()->subDays(20), WalletTransaction::TYPE_DEBIT, WalletTransaction::REASON_AD_REFUND, 4_000],
            [now()->subDays(40), WalletTransaction::TYPE_CREDIT, WalletTransaction::REASON_JOB_POSTING, 9_000],
            [now()->subDays(400), WalletTransaction::TYPE_CREDIT, WalletTransaction::REASON_MEMBERSHIP, 8_000],
        ];

        foreach ($entries as [$at, $type, $reason, $amount]) {
            DB::table('wallet_transactions')->insert([
                'wallet_id' => $revenue->id,
                'type' => $type,
                'reason' => $reason,
                'amount' => $amount,
                'currency' => 'ATT',
                'balance_after' => $revenue->balance,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        // Only the two most recent days and today's reversal fall in the daily
        // window, so the older entries must not leak into the total.
        $this->get(route('admin.dashboard', ['profit' => 'daily']))
            ->assertOk()
            ->assertSee('Profit for Atutu · Daily')
            ->assertSee('7,000 ATT')
            ->assertDontSee('12,000 ATT')
            ->assertSee('Average per day');

        // The four older weeks land in the twelve week window, and the week
        // holding only the ad refund paints below the axis.
        $this->get(route('admin.dashboard', ['profit' => 'weekly']))
            ->assertOk()
            ->assertSee('Profit for Atutu · Weekly')
            ->assertSee('12,000 ATT')
            ->assertSee('is-negative')
            ->assertSee('profit=monthly', false);

        // Twelve months reach the job posting but not the year-old membership,
        // which stays in the lifetime figure instead.
        $this->get(route('admin.dashboard', ['profit' => 'monthly']))
            ->assertOk()
            ->assertSee('Profit for Atutu · Monthly')
            ->assertSee('12,000 ATT')
            ->assertSee('Lifetime profit');

        // An unknown tab falls back to the daily graph instead of erroring.
        $this->get(route('admin.dashboard', ['profit' => 'hourly']))
            ->assertOk()
            ->assertSee('Profit for Atutu · Daily');
    }

    public function test_admin_can_ban_and_unban_a_user_and_tokens_are_revoked(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $user->createToken('mobile');

        $this->actingAs($admin)
            ->post(route('admin.users.ban', $user))
            ->assertRedirect();

        $user->refresh();
        $this->assertTrue($user->isBanned());
        $this->assertSame(0, $user->tokens()->count());

        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/me')->assertForbidden();

        $this->actingAs($admin)
            ->post(route('admin.users.ban', $user))
            ->assertRedirect();

        $this->assertNull($user->fresh()->banned_at);
    }

    public function test_admins_cannot_ban_themselves_or_other_admins(): void
    {
        $admin = $this->admin();
        $second = $this->admin(['email' => 'second@atutu.test']);

        $this->actingAs($admin)->post(route('admin.users.ban', $admin))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.users.ban', $second))->assertRedirect();

        $this->assertNull($admin->fresh()->banned_at);
        $this->assertNull($second->fresh()->banned_at);
    }

    public function test_admin_can_toggle_a_users_verified_badge(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.users.verify', $user))
            ->assertRedirect();

        $this->assertNotNull($user->fresh()->verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.user_verified',
            'subject_id' => $user->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.verify', $user))
            ->assertRedirect();

        $this->assertNull($user->fresh()->verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.user_unverified',
            'subject_id' => $user->id,
        ]);
    }

    public function test_admin_can_force_a_user_to_log_out_everywhere(): void
    {
        $admin = $this->admin();
        $admin->createToken('admin-browser');
        $user = User::factory()->create();
        $user->createToken('mobile');
        $user->createToken('tablet');

        DB::table('sessions')->insert([
            'id' => 'user-browser-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.logout', $user))
            ->assertRedirect();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.user_force_logout',
            'subject_id' => $user->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.logout', $admin))
            ->assertRedirect();

        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_admin_can_export_a_user_data_bundle(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create([
            'phone' => '+959100000009',
            'about' => 'Exported profile',
            'location' => 'Naypyidaw',
        ]);
        $user->createToken('mobile');

        $this->actingAs($admin)
            ->get(route('admin.users.export', $user))
            ->assertOk()
            ->assertHeader(
                'content-disposition',
                'attachment; filename="atutu-user-'.$user->id.'.json"',
            )
            ->assertJsonPath('user.phone', '+959100000009')
            ->assertJsonPath('user.about', 'Exported profile')
            ->assertJsonPath('user.location', 'Naypyidaw')
            ->assertJsonPath('stats.sessions', 1)
            ->assertJsonStructure([
                'exported_at',
                'exported_by',
                'user',
                'stats',
                'sessions',
                'devices',
                'blocks',
                'contacts',
                'conversations',
                'messages',
                'calls',
            ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.user_exported',
            'subject_id' => $user->id,
        ]);
    }

    public function test_banning_a_user_revokes_tokens_sessions_and_push_devices(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $user->createToken('device');
        \App\Modules\Integrations\Push\Models\DeviceToken::query()->create([
            'user_id' => $user->id,
            'token' => 'fcm-banned-token',
            'platform' => 'android',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.ban', $user))
            ->assertRedirect();

        $this->assertNotNull($user->fresh()->banned_at);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, $user->deviceTokens()->count());
    }

    public function test_admin_can_review_the_audit_log(): void
    {
        $admin = $this->admin();

        \App\Modules\Security\Models\AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => 'admin.test_action',
            'subject_type' => User::class,
            'subject_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'request_id' => 'req-audit-view',
            'metadata' => ['result' => 'ok'],
        ]);

        \App\Modules\Security\Models\AuditLog::query()->create([
            'actor_id' => $admin->id,
            'action' => 'auth.login',
            'ip_address' => '127.0.0.2',
            'request_id' => 'req-audit-signin',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.audit.index', ['tab' => 'all']))
            ->assertOk()
            ->assertSee('admin.test_action')
            ->assertSee('req-audit-view')
            ->assertSee('Admin actions')
            ->assertSee('Sign-ins &amp; OTP', false);

        $this->actingAs($admin)
            ->get(route('admin.audit.index', ['tab' => 'admin']))
            ->assertOk()
            ->assertSee('admin.test_action')
            ->assertDontSee('req-audit-signin');

        $this->actingAs($admin)
            ->get(route('admin.audit.index', ['tab' => 'access']))
            ->assertOk()
            ->assertSee('req-audit-signin')
            ->assertDontSee('req-audit-view');
    }

    public function test_user_detail_page_shows_profile_privacy_and_audit_sections(): void
    {
        $admin = $this->admin();
        $user = User::factory()->verified()->create([
            'name' => 'Detail User',
            'about' => 'Loves tea',
            'location' => 'Bago',
            'website' => 'https://detail.example.com',
            'gender' => User::GENDER_OTHER,
            'read_receipts' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.show', $user))
            ->assertOk()
            ->assertSee('Profile details')
            ->assertSee('Privacy &amp; preferences', false)
            ->assertSee('Loves tea')
            ->assertSee('Bago')
            ->assertSee('Active sessions')
            ->assertSee('Push devices')
            ->assertSee('Audit trail');
    }

    public function test_admin_create_command_provisions_a_working_account(): void
    {
        $this->artisan('admin:create', [
            'email' => 'owner@atutu.test',
            '--password' => 'super-secret-1',
        ])->assertSuccessful();

        $admin = User::query()->byEmail('owner@atutu.test')->sole();

        $this->assertTrue($admin->isAdmin());
        $this->assertTrue(Hash::check('super-secret-1', $admin->password));
    }
}
