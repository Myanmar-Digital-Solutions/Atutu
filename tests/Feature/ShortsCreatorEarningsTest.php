<?php

namespace Tests\Feature;

use App\Modules\Economy\Services\IncomeService;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortPlayBonus;
use App\Modules\Shorts\Models\ShortViewEvent;
use App\Modules\Shorts\Services\ShortBonuses;
use App\Modules\Shorts\Services\ShortTips;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A clip that cannot pay is a hobby, not a livelihood — so this is the money test.
 *
 * Two flows exist: a fan choosing to tip (viewer money, straight through the ledger)
 * and the platform paying for finished plays out of revenue it actually has. The first
 * must never invent money, the second must never spend money the platform does not
 * have, and neither may pay a creator for their own audience of one.
 */
class ShortsCreatorEarningsTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $fan;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creator = User::factory()->create(['name' => 'Ninn Wet']);
        $this->fan = User::factory()->create(['name' => 'Zaw Zaw']);
        $this->other = User::factory()->create(['name' => 'Hnin Wai La']);

        config([
            'atutu.shorts.tips_enabled' => true,
            'atutu.shorts.tip_min' => 100,
            'atutu.shorts.tip_max' => 50000,
            'atutu.shorts.tip_fee_bps' => 500,
            'atutu.shorts.play_bonus_enabled' => true,
            'atutu.shorts.play_bonus_per_view' => 4,
            'atutu.shorts.play_bonus_daily_cap' => 12,
        ]);
    }

    public function test_a_tip_moves_the_fans_money_to_the_creator_and_the_cut_to_the_platform(): void
    {
        $clip = $this->clip();
        $this->fund($this->fan, 20000);

        Sanctum::actingAs($this->fan);

        $this->postJson('/api/shorts/'.$clip->id.'/tip', [
            'amount' => 2000,
            'message' => '  Filmed this in my street  ',
        ])
            ->assertCreated()
            ->assertJsonPath('data.gross', 2000)
            ->assertJsonPath('data.fee', 100)
            ->assertJsonPath('data.net', 1900)
            ->assertJsonPath('data.message', 'Filmed this in my street')
            ->assertJsonPath('balance', 18000);

        $wallets = app(WalletService::class);

        $this->assertSame(1900, $this->balanceOf($this->creator));
        $this->assertSame(100, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->fresh()->balance);

        // The whole platform still nets zero: money moved, it was not created.
        $this->assertSame(0, (int) Wallet::query()->sum('balance'));

        $this->assertDatabaseHas('short_tips', [
            'short_id' => $clip->id,
            'creator_id' => $this->creator->id,
            'fan_id' => $this->fan->id,
            'amount' => 2000,
            'fee' => 100,
            'net_amount' => 1900,
        ]);

        $this->assertSame(1, UserNotification::query()->where('type', 'short.tip')->count());
    }

    public function test_a_creator_cannot_pay_themselves_and_a_tip_must_be_in_band(): void
    {
        $clip = $this->clip();

        Sanctum::actingAs($this->fan);
        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 50])->assertStatus(422);
        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 5000000])->assertStatus(422);

        $this->fund($this->creator, 20000);
        Sanctum::actingAs($this->creator);
        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 1000])->assertStatus(422);

        $this->assertDatabaseCount('short_tips', 0);
    }

    public function test_a_tip_cannot_reach_a_clip_its_viewer_was_never_allowed_to_watch(): void
    {
        $familyOnly = $this->clip(['visibility' => Short::VISIBILITY_FOLLOWERS]);

        $this->fund($this->fan, 20000);
        Sanctum::actingAs($this->fan);

        $this->postJson('/api/shorts/'.$familyOnly->id.'/tip', ['amount' => 1000])->assertStatus(403);

        $this->assertDatabaseCount('short_tips', 0);
        $this->assertSame(20000, $this->balanceOf($this->fan));
    }

    public function test_an_anonymous_tip_keeps_the_fans_name_out_of_the_notification(): void
    {
        $clip = $this->clip();
        $this->fund($this->fan, 20000);

        Sanctum::actingAs($this->fan);

        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 1000, 'anonymous' => true])
            ->assertCreated()
            ->assertJsonPath('data.anonymous', true);

        $notification = UserNotification::query()->where('type', 'short.tip')->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString('A viewer tipped you', (string) $notification->body);
        $this->assertStringNotContainsString($this->fan->name, (string) $notification->body);
    }

    public function test_a_finished_play_by_a_named_viewer_pays_the_creator_through_the_view_ping(): void
    {
        $clip = $this->clip();
        $this->fundPlatform(1000);

        Sanctum::actingAs($this->fan);

        $this->postJson('/api/shorts/'.$clip->id.'/view', ['completed' => true])
            ->assertStatus(202)
            ->assertJsonPath('counted', true);

        $this->assertSame(4, $this->balanceOf($this->creator));
        $this->assertDatabaseHas('short_play_bonuses', [
            'user_id' => $this->creator->id,
            'short_id' => $clip->id,
            'viewer_id' => $this->fan->id,
            'amount' => 4,
            'status' => ShortPlayBonus::STATUS_PAID,
        ]);

        // A wallet paid from revenue, not from nothing: the platform funded exactly the bonus.
        $this->assertSame(996, (int) app(WalletService::class)->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->fresh()->balance);
    }

    public function test_a_viewer_pays_a_creator_once_per_clip_per_day(): void
    {
        $clip = $this->clip();
        $this->fundPlatform(1000);
        $bonuses = app(ShortBonuses::class);

        $this->assertNotNull($this->accrue($bonuses, $clip, $this->fan));

        // The same viewer watching again the same day is the same attention, paid once.
        $this->assertNull($this->accrue($bonuses, $clip, $this->fan));

        // A different viewer is a different person, and is worth paying for.
        $this->assertNotNull($this->accrue($bonuses, $clip, $this->other));

        $this->assertSame(2, ShortPlayBonus::query()->where('short_id', $clip->id)->count());
    }

    public function test_nobody_is_paid_for_a_play_that_cannot_be_trusted(): void
    {
        $own = $this->clip();
        $this->fundPlatform(1000);
        $bonuses = app(ShortBonuses::class);

        // The creator watching their own clip is not an audience.
        $this->assertNull($this->accrue($bonuses, $own, $this->creator));

        // An unfinished swipe earns nothing.
        $skipped = ShortViewEvent::query()->create([
            'short_id' => $own->id,
            'user_id' => $this->fan->id,
            'completed' => false,
        ]);
        $this->assertNull($bonuses->accrue($own, $skipped, $this->fan));

        // An anonymous ping has nobody to pay and cannot be attributed later.
        $ghost = ShortViewEvent::query()->create([
            'short_id' => $own->id,
            'user_id' => null,
            'ip_hash' => hash('sha256', 'ghost'),
            'completed' => true,
        ]);
        $this->assertNull($bonuses->accrue($own, $ghost, null));

        $this->assertDatabaseCount('short_play_bonuses', 0);
    }

    public function test_the_daily_cap_bounds_what_one_creator_can_earn_from_plays(): void
    {
        $this->fundPlatform(1000);
        $bonuses = app(ShortBonuses::class);

        // Cap is 12 ATT at 4 per play: three paid views, then the ledger says stop.
        $first = $this->clip();
        $this->assertNotNull($this->accrue($bonuses, $first, $this->fan));
        $this->assertNotNull($this->accrue($bonuses, $first, $this->other));

        $third = $this->clip();
        $this->assertNotNull($this->accrue($bonuses, $third, User::factory()->create()));

        $fourth = $this->clip();
        $this->assertNull($this->accrue($bonuses, $fourth, User::factory()->create()));

        $this->assertSame(12, (int) ShortPlayBonus::query()->where('user_id', $this->creator->id)->sum('amount'));
    }

    public function test_a_bonus_waits_instead_of_printing_money_and_settles_when_revenue_arrives(): void
    {
        $clip = $this->clip();

        Sanctum::actingAs($this->fan);
        $this->postJson('/api/shorts/'.$clip->id.'/view', ['completed' => true])->assertStatus(202);

        // Nothing was funded, so the creator is owed rather than paid.
        $this->assertSame(0, $this->balanceOf($this->creator));
        $this->assertDatabaseHas('short_play_bonuses', ['status' => ShortPlayBonus::STATUS_PENDING]);

        $this->fundPlatform(1000);
        $this->artisan('shorts:pay-bonuses')->assertSuccessful();

        $this->assertSame(4, $this->balanceOf($this->creator));
        $this->assertDatabaseHas('short_play_bonuses', ['status' => ShortPlayBonus::STATUS_PAID]);
    }

    public function test_the_earnings_desk_totals_both_flows_and_never_leaks_to_a_guest(): void
    {
        $clip = $this->clip();

        $this->getJson('/api/shorts/creator/earnings')->assertUnauthorized();

        $this->fund($this->fan, 20000);
        $this->fundPlatform(1000);

        Sanctum::actingAs($this->fan);
        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 1000])->assertCreated();
        $this->postJson('/api/shorts/'.$clip->id.'/view', ['completed' => true])->assertStatus(202);

        // The fan's own desk is their own: paying somebody else earns you nothing.
        $this->getJson('/api/shorts/creator/earnings')
            ->assertOk()
            ->assertJsonPath('data.tips.earned', 0)
            ->assertJsonPath('data.wallet_balance', 19000);

        Sanctum::actingAs($this->creator);

        $desk = $this->getJson('/api/shorts/creator/earnings')
            ->assertOk()
            ->assertJsonPath('data.currency', 'ATT')
            ->assertJsonPath('data.tips.earned', 950)
            ->assertJsonPath('data.tips.count', 1)
            ->assertJsonPath('data.play_bonus.paid', 4)
            ->assertJsonPath('data.lifetime_earned', 954)
            ->assertJsonPath('data.wallet_balance', 954)
            ->assertJsonPath('data.recent_tips.0.amount', 950)
            ->json('data');

        $this->assertSame(4, $desk['play_bonus']['rate']);
        $this->assertSame(12, $desk['play_bonus']['daily_cap']);
        $this->assertSame(500, $desk['terms']['fee_bps']);
    }

    public function test_the_public_clip_page_opens_the_tip_door_without_showing_income(): void
    {
        $clip = $this->clip();
        $this->fund($this->fan, 20000);

        Sanctum::actingAs($this->fan);
        $this->postJson('/api/shorts/'.$clip->id.'/tip', ['amount' => 1000])->assertCreated();

        foreach ([
            $this->getJson('/api/shorts/'.$clip->id),
            $this->getJson('/api/shorts/creators/'.$this->creator->id),
        ] as $page) {
            $page->assertOk()
                ->assertJsonPath('tips.tips_enabled', true)
                ->assertJsonPath('tips.min', 100)
                ->assertJsonPath('tips.tips_received', 1)
                ->assertJsonPath('tips.suggested', [100, 500, 2000]);

            $this->assertStringNotContainsString(
                'wallet_balance',
                (string) json_encode($page->json('tips')),
                'A public page must advertise tipping, not publish what a creator earns.',
            );
        }
    }

    public function test_shorts_income_lands_in_the_creators_economy_category(): void
    {
        $income = app(IncomeService::class);

        $this->assertSame('creator', $income->categoryForReason(WalletTransaction::REASON_SHORT_TIP_IN));
        $this->assertSame('creator', $income->categoryForReason(WalletTransaction::REASON_SHORT_PLAY_BONUS));

        app(WalletService::class)->credit($this->creator, 1900, WalletTransaction::REASON_SHORT_TIP_IN);
        app(WalletService::class)->credit($this->creator, 400, WalletTransaction::REASON_SHORT_PLAY_BONUS);

        $totals = $income->categoryTotals($this->creator);

        $this->assertSame(2300, (int) $totals['creator']['amount']);
    }

    /**
     * The review desk ranks creators by reach, and a moderator who suspends an
     * account should be able to see what that account was earning first.
     */
    public function test_the_admin_leaderboard_shows_what_a_creator_earned(): void
    {
        $admin = User::factory()->admin()->create();
        $clip = $this->clip();

        $this->fund($this->fan, 20000);
        app(ShortTips::class)->tip($this->fan, $clip, ['amount' => 1000]);

        $bonuses = app(ShortBonuses::class);
        $this->fundPlatform(1000);
        $this->assertTrue($bonuses->payout($this->accrue($bonuses, $clip, $this->fan)));

        // A second viewer on the same day is a separate row, and with the revenue
        // account empty this one only waits — the desk must show it as owed.
        $this->fundPlatform(0);
        $this->assertFalse($bonuses->payout($this->accrue($bonuses, $clip, $this->other)));

        $this->actingAs($admin)
            ->get(route('admin.shorts.creators'))
            ->assertOk()
            ->assertSee('Earned')
            ->assertSee('Ninn Wet')
            ->assertSee('1 tip')
            ->assertSee('4 bonus owed');

        $this->actingAs(User::factory()->create())
            ->get(route('admin.shorts.creators'))
            ->assertForbidden();
    }

    private function accrue(ShortBonuses $bonuses, Short $clip, User $viewer): ?ShortPlayBonus
    {
        $event = ShortViewEvent::query()->create([
            'short_id' => $clip->id,
            'user_id' => $viewer->id,
            'completed' => true,
        ]);

        return $bonuses->accrue($clip->fresh(), $event, $viewer);
    }

    private function clip(array $attributes = []): Short
    {
        $path = 'shorts/'.$this->creator->id.'/'.Str::lower(Str::random(20)).'.mp4';
        Storage::disk('local')->put($path, 'ftypmp42 fake clip bytes');

        $clip = new Short();
        $clip->forceFill(array_merge([
            'user_id' => $this->creator->id,
            'caption' => 'Demo clip '.Str::lower(Str::random(4)),
            'video_path' => $path,
            'video_mime' => 'video/mp4',
            'video_size' => 8192,
            'duration_seconds' => 30,
            'width' => 720,
            'height' => 1280,
            'visibility' => Short::VISIBILITY_PUBLIC,
            'allow_comments' => true,
        ], $attributes))->save();

        return $clip;
    }

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function fundPlatform(int $amount): void
    {
        app(WalletService::class)->system(WalletService::ACCOUNT_PLATFORM_REVENUE)
            ->forceFill(['balance' => $amount])
            ->save();
    }

    private function balanceOf(User $user): int
    {
        return (int) app(WalletService::class)->wallet($user->fresh())->balance;
    }
}
