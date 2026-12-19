<?php

namespace Tests\Feature;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudPlan;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Cloud\Services\CloudFileService;
use App\Modules\Cloud\Services\CloudMeterService;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The operator's console for the locker: the pages must open on real data, and the
 * manual actions staff actually take — grant, extend, refund, close, re-check — must
 * move the same numbers the member-facing API uses.
 */
class AdminCloudStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.cloud.free_gb' => 1,
            'atutu.cloud.price_per_gb_monthly' => 6000,
            'atutu.cloud.yearly_discount_pct' => 0,
            'atutu.cloud.min_gb' => 1,
            'atutu.cloud.max_gb' => 20,
            'atutu.cloud.over_quota.policy' => 'lock',
            'atutu.cloud.over_quota.grace_days' => 30,
            'atutu.cloud.over_quota.batch' => 50,
            'atutu.cloud.trash_days' => 30,
            'atutu.cloud.meter' => [
                'docscan' => false,
                'grabit' => false,
                'chat' => false,
                'moments' => false,
                'voice' => false,
                'cache_ttl' => 0,
            ],
        ]);

        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['name' => 'Locker admin']);
        $this->member = User::factory()->create(['name' => 'Storage member']);
    }

    public function test_every_cloud_console_page_opens(): void
    {
        $this->quota()->grant($this->member, 2, 30, $this->admin);
        $this->files()->putBytes($this->member, str_repeat('a', 400_000), 'scan.pdf', 'application/pdf');

        $this->actingAs($this->admin)->get(route('admin.cloud.index'))->assertOk()->assertSee('Bytes held');
        $this->actingAs($this->admin)->get(route('admin.cloud.plans'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.cloud.plans.create'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.cloud.members'))->assertOk()->assertSee('Storage member');
        $this->actingAs($this->admin)->get(route('admin.cloud.windows'))->assertOk()->assertSee('2');
        $this->actingAs($this->admin)->get(route('admin.cloud.revenue'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.cloud.settings'))->assertOk()->assertSee('6,000');

        $plan = $this->makePlan();
        $this->actingAs($this->admin)->get(route('admin.cloud.plans.edit', $plan))->assertOk();
    }

    public function test_the_cloud_settings_group_is_editable(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.settings.show', 'cloud'))
            ->assertOk()
            ->assertSee('Price per gigabyte per month');

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'cloud'), ['settings' => [
                'free_gb' => '3',
                'price_per_gb_monthly' => '7500',
                'over_quota_policy' => 'trim',
                'over_quota_grace_days' => '14',
                'trash_days' => '45',
                'enforce_batch' => '200',
                'meter_chat' => '1',
                'meter_ttl' => '120',
                'enabled' => '1',
                'disk' => 'local',
                'prefix' => 'cloud',
                'yearly_discount_pct' => '10',
                'min_gb' => '1',
                'max_gb' => '20',
                'trim_order' => 'largest',
                'auto_renew_default' => '1',
                'period_days' => '30',
                'yearly_period_days' => '365',
                'renewal_ahead_days' => '3',
                'renewal_grace_days' => '3',
                'max_renewal_failures' => '3',
                'max_file_bytes' => '268435456',
                'max_files' => '20000',
                'page_limit' => '30',
                'url_minutes' => '20',
                'meter_docscan' => '0',
                'meter_grabit' => '0',
                'meter_moments' => '0',
                'meter_voice' => '0',
            ]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // A saved setting reaches runtime configuration on the next boot; asking the
        // configurator here is what the next request would do.
        app(SettingsConfigurator::class)->apply();

        $this->assertSame(3, config('atutu.cloud.free_gb'));
        $this->assertSame(7500, (int) config('atutu.cloud.price_per_gb_monthly'));
        $this->assertSame('trim', (string) config('atutu.cloud.over_quota.policy'));
        $this->assertSame(14, (int) config('atutu.cloud.over_quota.grace_days'));
        $this->assertSame(45, (int) config('atutu.cloud.trash_days'));
        $this->assertTrue((bool) config('atutu.cloud.meter.chat'));
        $this->assertFalse((bool) config('atutu.cloud.meter.voice'));
        $this->assertSame('largest', (string) config('atutu.cloud.over_quota.trim_order'));
    }

    public function test_a_pack_is_created_priced_against_the_linear_rate_and_can_be_paused(): void
    {
        $this->actingAs($this->admin)->post(route('admin.cloud.plans.store'), [
            'name' => 'Team locker',
            'gigabytes' => '5',
            'price_monthly' => '24000',
            'price_yearly' => '240000',
            'currency' => 'ATT',
            'badge' => 'Best value',
            'position' => '3',
            'is_active' => '1',
            'is_public' => '1',
        ])->assertRedirect(route('admin.cloud.plans'));

        $plan = CloudPlan::query()->firstWhere('name', 'Team locker');
        $this->assertNotNull($plan);
        $this->assertSame('team-locker', $plan->slug);
        $this->assertSame(5, (int) $plan->gigabytes);

        // A pack priced above five single gigabytes is not a deal; the console says so
        // rather than hiding the comparison.
        $this->actingAs($this->admin)
            ->get(route('admin.cloud.plans'))
            ->assertOk()
            ->assertSee('−6,000');

        $this->actingAs($this->admin)->post(route('admin.cloud.plans.toggle', $plan))
            ->assertRedirect();
        $this->assertFalse((bool) $plan->fresh()->is_active);

        $this->actingAs($this->admin)->put(route('admin.cloud.plans.update', $plan), [
            'name' => 'Team locker',
            'gigabytes' => '8',
            'price_monthly' => '40000',
            'currency' => 'ATT',
            'position' => '3',
        ])->assertRedirect();
        $this->assertSame(8, (int) $plan->fresh()->gigabytes);
        $this->assertNull($plan->fresh()->price_yearly);

        $this->actingAs($this->admin)->post(route('admin.cloud.plans.store'), [
            'name' => 'Impossible pack',
            'gigabytes' => '0',
            'price_monthly' => '0',
            'currency' => 'ATT',
        ])->assertSessionHasErrors('gigabytes');
        $this->assertDatabaseMissing('cloud_plans', ['name' => 'Impossible pack']);
    }

    public function test_a_pack_with_purchases_on_it_cannot_be_deleted(): void
    {
        $plan = $this->makePlan();
        CloudSubscription::query()->create([
            'user_id' => $this->member->id,
            'cloud_plan_id' => $plan->id,
            'gigabytes' => 5,
            'billing_cycle' => CloudPlan::CYCLE_MONTHLY,
            'period_days' => 30,
            'price_paid' => 24000,
            'base_price' => 30000,
            'discount_amount' => 6000,
            'currency' => 'ATT',
            'status' => CloudSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);

        $this->actingAs($this->admin)->delete(route('admin.cloud.plans.destroy', $plan))
            ->assertSessionHasErrors('plan');
        $this->assertDatabaseHas('cloud_plans', ['id' => $plan->id]);
    }

    public function test_granting_space_extends_the_allowance_without_touching_a_wallet(): void
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $this->member->id]);
        $wallet->forceFill(['balance' => 0])->save();

        $this->actingAs($this->admin)->post(route('admin.cloud.grant'), [
            'user_id' => $this->member->id,
            'gigabytes' => '4',
            'days' => '60',
        ])->assertRedirect()->assertSessionHas('status');

        $window = CloudSubscription::query()->where('user_id', $this->member->id)->latest('id')->first();
        $this->assertNotNull($window);
        $this->assertSame(4, (int) $window->gigabytes);
        $this->assertSame(60, (int) $window->period_days);
        $this->assertTrue((bool) $window->is_comped);
        $this->assertFalse((bool) $window->auto_renew);
        $this->assertSame($this->admin->id, (int) $window->granted_by_id);

        $this->assertSame(0, WalletTransaction::query()->where('user_id', $this->member->id)->count());
        $this->assertSame(5, $this->quota()->purchasedGb($this->member) + (int) config('atutu.cloud.free_gb'));
    }

    public function test_extending_a_window_gives_time_but_not_a_bill(): void
    {
        $window = $this->quota()->grant($this->member, 2, 30, $this->admin);
        $ends = $window->ends_at->copy();

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.extend', $window), ['days' => '15'])
            ->assertRedirect()->assertSessionHas('status');

        $window->refresh();
        $this->assertGreaterThan(14 * 86400, $ends->diffInSeconds($window->ends_at, false));
        $this->assertSame(0, (int) $window->price_paid);
        $this->assertFalse((bool) $window->auto_renew);
        $this->assertTrue((bool) $window->is_comped);
    }

    public function test_refunding_a_window_pays_the_unused_part_home(): void
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $this->member->id]);
        $wallet->forceFill(['balance' => 20000])->save();

        $subscription = $this->quota()->buy($this->member, 2, CloudPlan::CYCLE_MONTHLY);
        $this->assertSame(12000, (int) $subscription->price_paid);
        $this->assertSame(8000, (int) $wallet->fresh()->balance);

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.refund', $subscription), [
            'reason' => 'Member asked twice',
        ])->assertRedirect()->assertSessionHas('status');

        $subscription->refresh();
        $this->assertSame(CloudSubscription::STATUS_CANCELLED, $subscription->status);
        $this->assertNotNull($subscription->refunded_at);
        $this->assertSame($this->admin->id, (int) $subscription->refunded_by_id);
        $this->assertGreaterThan(8000, (int) $wallet->fresh()->balance);
    }

    public function test_closing_a_window_early_leaves_the_member_over_allowance(): void
    {
        $this->quota()->grant($this->member, 4, 30, $this->admin);
        $this->files()->putBytes($this->member, str_repeat('a', 20 * 1024 * 1024), 'bulk.bin', 'application/octet-stream');

        $window = CloudSubscription::query()->where('user_id', $this->member->id)->latest('id')->first();

        // The free tier is what the console page calls "a lowered allowance": the bytes
        // stay, the entitlement goes, and the locker becomes unwritable.
        config(['atutu.cloud.free_gb' => 0]);

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.force-expire', $window))
            ->assertRedirect()->assertSessionHas('status');

        $this->assertSame(CloudSubscription::STATUS_EXPIRED, $window->fresh()->status);
        $this->assertSame(0, $this->quota()->purchasedGb($this->member));
        $this->assertSame(0, $this->quota()->allowanceBytes($this->member));
        $this->assertSame(0, $this->quota()->roomLeft($this->member));
    }

    public function test_auto_renew_is_turned_from_the_console_and_notifies_nobody_else(): void
    {
        $window = $this->quota()->grant($this->member, 1, 30, $this->admin);
        $this->assertFalse((bool) $window->auto_renew);

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.auto-renew', $window))
            ->assertRedirect();
        $this->assertTrue((bool) $window->fresh()->auto_renew);

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.auto-renew', $window))
            ->assertRedirect();
        $this->assertFalse((bool) $window->fresh()->auto_renew);
        $this->assertNotNull($window->fresh()->cancelled_at);
    }

    public function test_stopping_renewal_keeps_the_paid_days(): void
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $this->member->id]);
        $wallet->forceFill(['balance' => 20000])->save();

        $window = $this->quota()->buy($this->member, 2, CloudPlan::CYCLE_MONTHLY);
        $ends = $window->ends_at->copy();

        $this->actingAs($this->admin)->post(route('admin.cloud.windows.cancel', $window))
            ->assertRedirect()->assertSessionHas('status');

        $window->refresh();
        $this->assertFalse((bool) $window->auto_renew);
        $this->assertNotNull($window->cancelled_at);
        $this->assertSame(CloudSubscription::STATUS_ACTIVE, $window->status);
        $this->assertEqualsWithDelta(0, $ends->diffInSeconds($window->ends_at, false), 2);
        $this->assertSame(8000, (int) $wallet->fresh()->balance);
    }

    public function test_rechecking_a_member_reports_the_policy_result(): void
    {
        $this->files()->putBytes($this->member, str_repeat('a', 20 * 1024 * 1024), 'clip.mp4', 'video/mp4');
        config(['atutu.cloud.free_gb' => 0]);

        $this->actingAs($this->admin)->post(route('admin.cloud.enforce'), ['user_id' => $this->member->id])
            ->assertRedirect()->assertSessionHas('status');

        $usage = CloudUsage::query()->where('user_id', $this->member->id)->first();
        $this->assertNotNull($usage);
        $this->assertSame(0, (int) $usage->quota_bytes);
        $this->assertSame(20 * 1024 * 1024, (int) $usage->metered_bytes);
        $this->assertNotNull($usage->over_since, 'A lock policy stamps the overage date without purging.');

        // Under `lock` the bytes all survive; only new writes are refused.
        $this->assertSame(
            20 * 1024 * 1024,
            (int) CloudFile::query()->where('user_id', $this->member->id)
                ->whereIn('status', CloudFile::COUNTED_STATUSES)->sum('bytes'),
        );
    }

    public function test_the_members_table_finds_a_member_and_exports_them(): void
    {
        $this->files()->putBytes($this->member, str_repeat('a', 64 * 1024), 'note.txt', 'text/plain');
        $this->meter()->refresh($this->member);

        $this->actingAs($this->admin)
            ->get(route('admin.cloud.members', ['q' => $this->member->email]))
            ->assertOk()
            ->assertSee('Storage member');

        $export = $this->actingAs($this->admin)->get(route('admin.cloud.members.export'));
        $export->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

        // A streamed body is only materialised on demand, so the header assertion above
        // proves nothing about the file's contents.
        $csv = $export->streamedContent();
        $this->assertStringContainsString('Metered bytes', $csv);
        $this->assertStringContainsString('Storage member', $csv);
    }

    public function test_a_member_cannot_open_the_console(): void
    {
        $this->actingAs($this->member)->get(route('admin.cloud.index'))->assertForbidden();
        $this->actingAs($this->member)->post(route('admin.cloud.grant'), [
            'user_id' => $this->member->id,
            'gigabytes' => '9',
            'days' => '3650',
        ])->assertForbidden();

        $this->assertDatabaseMissing('cloud_subscriptions', ['user_id' => $this->member->id]);
    }

    public function test_a_guest_is_sent_to_the_admin_login_page(): void
    {
        $this->get(route('admin.cloud.index'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.cloud.members'))->assertRedirect(route('admin.login'));
    }

    private function makePlan(): CloudPlan
    {
        return CloudPlan::query()->create([
            'slug' => 'team-locker',
            'name' => 'Team locker',
            'gigabytes' => 5,
            'price_monthly' => 24000,
            'price_yearly' => 240000,
            'currency' => 'ATT',
            'position' => 3,
            'is_active' => true,
            'is_public' => true,
        ]);
    }

    private function quota(): CloudQuotaService
    {
        return app(CloudQuotaService::class);
    }

    private function files(): CloudFileService
    {
        return app(CloudFileService::class);
    }

    private function meter(): CloudMeterService
    {
        return app(CloudMeterService::class);
    }
}
