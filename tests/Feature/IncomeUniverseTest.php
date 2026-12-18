<?php

namespace Tests\Feature;

use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Learning\Models\Course;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IncomeUniverseTest extends TestCase
{
    use RefreshDatabase;

    private function credit(User $user, int $amount, string $reason = WalletTransaction::REASON_HIRE_EARNING): WalletTransaction
    {
        return app(WalletService::class)->credit($user, $amount, $reason, null, 'Income universe test');
    }

    private function profile(User $user, array $attributes = []): IncomeProfile
    {
        return IncomeProfile::query()->create(array_merge([
            'user_id' => $user->id,
            'headline' => 'HireMe professional',
            'is_public' => true,
            'show_amounts' => true,
            'currency' => 'ATT',
        ], $attributes));
    }

    public function test_income_summary_aggregates_every_stream_and_subtracts_reversals(): void
    {
        $user = User::factory()->create();

        $this->credit($user, 100000, WalletTransaction::REASON_HIRE_EARNING);
        $this->credit($user, 50000, WalletTransaction::REASON_TEAM_EARNING);
        $this->credit($user, 40000, WalletTransaction::REASON_VENDOR_SALE);
        $this->credit($user, 30000, WalletTransaction::REASON_ROYALTY_EARNING);
        $this->credit($user, 20000, WalletTransaction::REASON_STAY_EARNING);
        $this->credit($user, 10000, WalletTransaction::REASON_JOB_REFERRAL_REWARD);
        $this->credit($user, 5000, WalletTransaction::REASON_SAVINGS_INTEREST);

        app(WalletService::class)->debit($user, 10000, WalletTransaction::REASON_TEAM_EARNING_REVERSAL);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/income/summary')->assertOk();

        $response->assertJsonPath('data.totals.lifetime', 245000)
            ->assertJsonPath('data.totals.income_sources', 7)
            ->assertJsonPath('data.totals.payouts', 7)
            ->assertJsonPath('data.totals.tier.key', 'earner');

        $categories = collect($response->json('data.categories'))->keyBy('key');

        $this->assertSame(100000, $categories['work']['amount']);
        $this->assertSame(40000, $categories['crew']['amount']);
        $this->assertSame(1, $categories['crew']['count']);
        $this->assertSame(40000, $categories['business']['amount']);
        $this->assertTrue($categories['work']['share_bps'] > 3000);
        $this->assertFalse($response->json('data.profile.is_public'));
    }

    public function test_monthly_series_and_recent_income_follow_the_ledger(): void
    {
        $user = User::factory()->create();
        $this->credit($user, 12000, WalletTransaction::REASON_VENDOR_SALE);
        $this->credit($user, 8000, WalletTransaction::REASON_MUSIC_TIP_IN);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/income/summary')->assertOk();

        $series = collect($response->json('data.monthly'));
        $this->assertCount(6, $series);
        $this->assertSame(now()->format('Y-m'), $series->last()['month']);
        $this->assertSame(20000, $series->last()['amount']);

        $recent = collect($response->json('data.recent'));
        $this->assertCount(2, $recent);
        $this->assertSame('Music tip', $recent->first()['label']);
        $this->assertSame('creator', $recent->first()['category']);
    }

    public function test_leaderboard_only_lists_public_profiles_and_honours_amount_privacy(): void
    {
        $viewer = User::factory()->create(['name' => 'Viewer']);
        $hidden = User::factory()->create(['name' => 'Hidden Earner']);
        $private = User::factory()->create(['name' => 'Private Earner']);

        $this->profile($viewer, ['show_amounts' => true]);
        $this->profile($hidden, ['show_amounts' => false]);
        IncomeProfile::query()->create([
            'user_id' => $private->id,
            'is_public' => false,
            'show_amounts' => true,
            'currency' => 'ATT',
        ]);

        $this->credit($viewer, 500000);
        $this->credit($hidden, 300000);
        $this->credit($private, 900000);

        Sanctum::actingAs($viewer);
        $response = $this->getJson('/api/v1/income/leaderboard?period=12m')->assertOk();

        $response->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user.id', $viewer->id)
            ->assertJsonPath('data.0.amount', 500000)
            ->assertJsonPath('data.1.user.id', $hidden->id)
            ->assertJsonPath('data.1.amount', null)
            ->assertJsonPath('meta.me.rank', 1);

        $this->assertCount(7, $response->json('meta.catalog'));

        Sanctum::actingAs($hidden);
        $ownView = $this->getJson('/api/v1/income/leaderboard?period=12m')->assertOk();
        $ownEntry = collect($ownView->json('data'))->firstWhere('user.id', $hidden->id);

        $this->assertNotNull($ownEntry);
        $this->assertSame(300000, $ownEntry['amount']);
        $this->assertSame(500000, $ownView->json('data.0.amount'));

        Sanctum::actingAs($private);
        $privateView = $this->getJson('/api/v1/income/leaderboard?period=12m')->assertOk();
        $privateView->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.me', null);
        $this->assertNotContains($private->id, collect($privateView->json('data'))->pluck('user.id'));
    }

    public function test_member_can_publish_an_income_profile_and_choose_categories(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->patchJson('/api/v1/income/profile', [
            'headline' => 'Electrician and solar installer',
            'categories' => ['work', 'services'],
            'is_public' => true,
            'show_amounts' => true,
            'monthly_goal' => 750000,
            'currency' => 'att',
        ])->assertOk();

        $response->assertJsonPath('data.headline', 'Electrician and solar installer')
            ->assertJsonPath('data.categories', ['work', 'services'])
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.show_amounts', true)
            ->assertJsonPath('data.monthly_goal', 750000)
            ->assertJsonPath('data.currency', 'ATT')
            ->assertJsonPath('data.exists', true);

        $this->assertDatabaseHas('income_profiles', [
            'user_id' => $user->id,
            'is_public' => 1,
            'monthly_goal' => 750000,
        ]);
    }

    public function test_income_profile_rejects_unknown_streams_and_bad_goals(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/income/profile', [
            'categories' => ['work', 'not-a-stream'],
        ])->assertUnprocessable();

        $this->patchJson('/api/v1/income/profile', [
            'monthly_goal' => -1,
        ])->assertUnprocessable();

        $this->patchJson('/api/v1/income/profile', [
            'currency' => 'kyat',
        ])->assertUnprocessable();
    }

    public function test_opportunities_describe_every_way_to_earn_and_its_setup_state(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/income/opportunities')->assertOk();

        $response->assertJsonCount(8, 'data')
            ->assertJsonPath('data.0.key', 'work')
            ->assertJsonPath('data.0.action', 'jobs')
            ->assertJsonPath('data.1.key', 'gig')
            ->assertJsonPath('data.1.action', 'gigs')
            ->assertJsonPath('data.2.key', 'professional')
            ->assertJsonPath('data.2.status', 'setup')
            ->assertJsonPath('data.3.key', 'crew')
            ->assertJsonPath('data.3.status', 'setup')
            ->assertJsonPath('data.5.key', 'resell')
            ->assertJsonPath('data.5.action', 'resell');

        $this->assertCount(7, $response->json('meta.catalog'));
    }

    public function test_universal_discovery_reaches_every_module_and_filters_by_group(): void
    {
        $owner = User::factory()->create(['name' => 'Zephyr Owner']);
        $term = 'Zephyr';

        JobPosting::query()->create([
            'title' => 'Zephyr site supervisor',
            'slug' => 'zephyr-site-supervisor-'.Str::lower(Str::random(6)),
            'company' => 'Zephyr Works',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'location' => 'Yangon',
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'description' => 'Supervise the Zephyr build.',
            'salary_min' => 500000,
            'salary_max' => 800000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Business::query()->create([
            'name' => 'Zephyr Tea House',
            'slug' => 'zephyr-tea-'.Str::lower(Str::random(6)),
            'category' => Business::CATEGORY_RETAIL,
            'is_active' => true,
        ]);

        Course::query()->create([
            'user_id' => $owner->id,
            'title' => 'Zephyr design masterclass',
            'slug' => 'zephyr-design-'.Str::lower(Str::random(6)),
            'subtitle' => 'Design calm spaces',
            'description' => 'A practical course.',
            'category' => Course::CATEGORY_DEVELOPMENT,
            'level' => Course::LEVEL_BEGINNER,
            'language' => 'en',
            'price' => 20000,
            'currency' => 'ATT',
            'outcomes' => [],
            'requirements' => [],
            'audience' => [],
            'lessons_count' => 1,
            'total_duration_seconds' => 600,
            'is_published' => true,
            'published_at' => now(),
        ]);

        WellnessVenue::query()->create([
            'slug' => 'zephyr-wellness-'.Str::lower(Str::random(6)),
            'name' => 'Zephyr Yoga Studio',
            'type' => 'yoga',
            'address' => '12 Kan Yeik Thar Road',
            'city' => 'Yangon',
            'open_time' => '08:00',
            'close_time' => '20:00',
            'currency' => 'ATT',
            'status' => WellnessVenue::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        Sanctum::actingAs($owner);

        $response = $this->getJson('/api/v1/discover?q='.$term)->assertOk();

        $types = collect($response->json('data.groups'))->pluck('type')->all();
        $this->assertContains('job', $types);
        $this->assertContains('business', $types);
        $this->assertContains('course', $types);
        $this->assertContains('wellness', $types);
        $this->assertSame(4, $response->json('data.total'));
        $this->assertCount(6, $response->json('meta.catalog'));

        $workOnly = $this->getJson('/api/v1/discover?q='.$term.'&group=work')->assertOk();
        $workTypes = collect($workOnly->json('data.groups'))->pluck('type')->all();
        $this->assertSame(['job'], $workTypes);

        $this->getJson('/api/v1/discover?q='.$term.'&types=job,wellness')->assertOk()
            ->assertJsonPath('data.total', 2);
    }

    public function test_discovery_with_an_empty_term_returns_catalog_meta_and_rejects_bad_groups(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/discover')->assertOk()
            ->assertJsonPath('data.total', 0)
            ->assertJsonCount(0, 'data.groups')
            ->assertJsonCount(6, 'meta.catalog');

        $this->getJson('/api/v1/discover?q=test&group=unknown')->assertUnprocessable();
        $this->getJson('/api/v1/discover?q=test&limit=50')->assertUnprocessable();
    }
}
