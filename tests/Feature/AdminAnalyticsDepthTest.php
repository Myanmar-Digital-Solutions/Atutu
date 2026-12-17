<?php

namespace Tests\Feature;

use App\Modules\Analytics\Services\AnalyticsService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The depth panels on /admin/analytics: how sticky the base is, whether sign-ups
 * come back, how far a member walks and where the app gets opened.
 */
class AdminAnalyticsDepthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A message and an app open are the two things that count as being active.
     */
    private function letMemberBeActive(User $user, string $at): void
    {
        $conversation = DB::table('conversations')->insertGetId([
            'type' => 'direct',
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        DB::table('messages')->insert([
            'conversation_id' => $conversation,
            'user_id' => $user->id,
            'body' => 'Mingalarpar',
            'type' => 'text',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function letMemberOpenApp(User $user, string $at): void
    {
        $device = DB::table('devices')->insertGetId([
            'user_id' => $user->id,
            'install_id' => 'install-'.$user->id,
            'platform' => 'android',
            'uninstall_secret' => 'secret-'.$user->id,
            'first_seen_at' => $at,
            'last_seen_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        DB::table('device_events')->insert([
            'device_id' => $device,
            'user_id' => $user->id,
            'name' => 'app_open',
            'occurred_at' => $at,
            'created_at' => $at,
        ]);
    }

    public function test_stickiness_separates_daily_weekly_and_monthly_actives(): void
    {
        $daily = User::factory()->create();
        $monthly = User::factory()->create();

        $this->letMemberBeActive($daily, now()->toDateTimeString());
        $this->letMemberOpenApp($monthly, now()->subDays(20)->toDateTimeString());

        $stickiness = app(AnalyticsService::class)->stickiness();

        $this->assertSame(1, $stickiness['dau']);
        $this->assertSame(1, $stickiness['wau']);
        $this->assertSame(2, $stickiness['mau']);
        $this->assertSame(50, $stickiness['ratio']);
        $this->assertSame(
            ['dau', 'wau', 'mau', 'ratio'],
            array_keys($stickiness),
            'the panel reads these four figures and nothing else',
        );
    }

    public function test_a_member_posting_twice_a_day_is_only_counted_once(): void
    {
        $member = User::factory()->create();

        $this->letMemberBeActive($member, now()->subHours(5)->toDateTimeString());
        $this->letMemberBeActive($member, now()->toDateTimeString());

        $this->assertSame(1, app(AnalyticsService::class)->stickiness()['dau']);
    }

    public function test_retention_measures_a_cohort_against_the_weeks_that_follow(): void
    {
        // The clock is parked on a Sunday so every fixture week is a full one.
        $this->travelTo('2026-11-29 12:00:00');

        try {
            $joined = now()->subDays(20);

            $anchor = User::factory()->create(['created_at' => $joined]);
            $buddy = User::factory()->create(['created_at' => $joined]);
            $quiet = User::factory()->create(['created_at' => $joined]);

            // Two of the three post in their joining week, and the anchor returns
            // two weeks on; the week after that nobody has reached yet.
            $this->letMemberBeActive($anchor, now()->subDays(19)->toDateTimeString());
            $this->letMemberBeActive($buddy, now()->subDays(19)->toDateTimeString());
            $this->letMemberBeActive($anchor, now()->subDays(5)->toDateTimeString());

            $retention = app(AnalyticsService::class)->retention(3, 4);
        } finally {
            $this->travelBack();
        }

        $this->assertSame(3, $retention['joined']);
        $this->assertCount(5, $retention['spans']);

        // Only the week that actually had sign-ups is listed.
        $this->assertCount(1, $retention['cohorts']);

        $cohort = $retention['cohorts'][0];
        $this->assertSame('9 Nov', $cohort['label']);
        $this->assertSame(3, $cohort['size']);
        $this->assertSame([67, 0, 33, null, null], $cohort['retained']);
    }

    public function test_the_funnel_keeps_every_gate_it_passed_before(): void
    {
        $walker = User::factory()->verified()->create();
        User::factory()->create();

        DB::table('wallets')->insert([
            'user_id' => $walker->id,
            'balance' => 0,
            'currency' => 'ATT',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('orders')->insert([
            'user_id' => $walker->id,
            'number' => 'ATU-1',
            'status' => 'paid',
            'payment_status' => 'paid',
            'subtotal' => 5000,
            'total' => 5000,
            'currency' => 'MMK',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $funnel = collect(app(AnalyticsService::class)->conversionFunnel(30));

        $this->assertSame(['joined', 'verified', 'wallet', 'paid'], $funnel->pluck('key')->all());
        $this->assertSame([2, 1, 1, 1], $funnel->pluck('count')->all());
        $this->assertSame([100, 50, 50, 50], $funnel->pluck('share')->all());
        $this->assertSame([null, 1, 0, 0], $funnel->pluck('dropped')->all());

        // A hint stays inside its own gate: the windowed count may never exceed
        // the bar it sits under, which ungated counting used to allow.
        $this->assertSame('opened a wallet in the window: 1', $funnel->firstWhere('key', 'wallet')['hint']);
        $this->assertSame('paid in the window: 1', $funnel->firstWhere('key', 'paid')['hint']);
    }

    public function test_mini_app_reach_counts_members_once_per_app(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        DB::table('mini_apps')->insert([
            ['slug' => 'bus-guide', 'name' => 'Bus Guide', 'created_at' => now(), 'updated_at' => now()],
            ['slug' => 'wallet-lite', 'name' => 'Wallet', 'created_at' => now(), 'updated_at' => now()],
        ]);

        foreach ([[$first->id, 'bus-guide'], [$second->id, 'bus-guide'], [$first->id, 'wallet-lite']] as [$who, $slug]) {
            DB::table('mini_app_launches')->insert([
                'user_id' => $who,
                'slug' => $slug,
                'launched_at' => now()->toDateTimeString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $usage = app(AnalyticsService::class)->miniAppUsage(30, 5);

        $this->assertSame(2, $usage['people']);
        $this->assertSame(2, $usage['apps']);
        $this->assertSame('Bus Guide', $usage['rows'][0]['name']);
        $this->assertSame(2, $usage['rows'][0]['members']);
        $this->assertSame(100, $usage['rows'][0]['share']);
        $this->assertSame(50, $usage['rows'][1]['share']);
    }

    public function test_a_mini_app_nobody_reached_stays_out_of_the_ranking(): void
    {
        $member = User::factory()->create();

        DB::table('mini_apps')->insert([
            'slug' => 'never-opened',
            'name' => 'Never Opened',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('mini_app_launches')->insert([
            'user_id' => $member->id,
            'slug' => 'bus-guide',
            'launched_at' => now()->subYear()->toDateTimeString(),
            'created_at' => now()->subYear(),
            'updated_at' => now()->subYear(),
        ]);

        $usage = app(AnalyticsService::class)->miniAppUsage(30, 5);

        $this->assertSame([], $usage['rows']);
        $this->assertSame(0, $usage['people']);
    }

    public function test_geography_snaps_a_report_to_the_nearest_city(): void
    {
        $local = User::factory()->create();
        $abroad = User::factory()->create();

        DB::table('countries')->insert([
            'code' => 'MM',
            'name' => 'Myanmar',
            'dial_code' => '95',
            'currency_code' => 'MMK',
            'timezone' => 'Asia/Yangon',
            'default_locale' => 'my',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('cities')->insert([
            'country_code' => 'MM',
            'slug' => 'yangon',
            'name' => 'Yangon',
            'latitude' => 16.8661,
            'longitude' => 96.1951,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$local, $abroad] as $index => $member) {
            $device = DB::table('devices')->insertGetId([
                'user_id' => $member->id,
                'install_id' => 'geo-'.$member->id,
                'platform' => 'ios',
                'uninstall_secret' => 'geo-secret-'.$member->id,
                'first_seen_at' => now()->subDay(),
                'last_seen_at' => now()->subDay(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('device_locations')->insert([
                'device_id' => $device,
                'user_id' => $member->id,
                // The second point is Mandalay, which the catalog here does not hold.
                'latitude' => $index === 0 ? 16.87 : 21.97,
                'longitude' => $index === 0 ? 96.2 : 96.08,
                'captured_at' => now()->subHours(6),
                'created_at' => now(),
            ]);
        }

        $geo = app(AnalyticsService::class)->geography(30);

        $this->assertSame(2, $geo['people']);
        $this->assertSame(['Yangon', 'Somewhere else'], array_column($geo['rows'], 'name'));
        $this->assertSame([1, 1], array_column($geo['rows'], 'members'));
        $this->assertSame('iOS', $geo['platforms'][0]['name']);
        $this->assertSame(2, $geo['platforms'][0]['devices']);
    }

    public function test_the_analytics_screen_renders_every_depth_panel(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $member = User::factory()->create();
        $this->letMemberBeActive($member, now()->toDateTimeString());

        $this->get('/admin/analytics')
            ->assertOk()
            ->assertSee('Stickiness')
            ->assertSee('Activation funnel')
            ->assertSee('Retention cohorts')
            ->assertSee('Mini app reach')
            ->assertSee('Where members are');
    }

    public function test_the_depth_panels_survive_a_database_with_nothing_in_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/admin/analytics?days=90')
            ->assertOk()
            ->assertSee('No app opened in this window.');
    }
}
