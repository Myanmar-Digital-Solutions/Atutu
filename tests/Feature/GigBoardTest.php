<?php

namespace Tests\Feature;

use App\Modules\Economy\Services\GoService;
use App\Modules\Economy\Services\IncomeService;
use App\Modules\Jobs\Models\Gig;
use App\Modules\Jobs\Models\GigApplication;
use App\Modules\Jobs\Services\GigBoardService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The gig board money path: a wage bill frozen into escrow when a job is posted,
 * paid out one worker at a time, and handed back for whatever was never spent.
 *
 * Every test ends where it started on total supply — the only thing a gig may do
 * is move ATT between a poster, a worker and the clearing account.
 */
class GigBoardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.jobs.gigs.require_approval' => false,
            'atutu.jobs.gigs.min_wage' => 500,
            'atutu.jobs.gigs.max_wage' => 25000,
            'atutu.jobs.gigs.max_slots' => 3,
            'atutu.jobs.gigs.auto_release_days' => 3,
            'atutu.jobs.gigs.expire_after_days' => 7,
        ]);
    }

    public function test_posting_a_gig_holds_the_whole_wage_bill_in_escrow(): void
    {
        $poster = $this->member(9000);
        $before = $this->supply();

        $gig = $this->service()->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 3]));

        $this->assertSame(Gig::STATUS_OPEN, $gig->status);
        $this->assertSame(6000, $gig->escrow_amount);
        $this->assertSame(Gig::ESCROW_HELD, $gig->escrow_status);
        $this->assertSame(3000, $this->wallet($poster));
        $this->assertSame(6000, $this->clearing()->balance);
        $this->assertSame($before, $this->supply());

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $poster->id,
            'reason' => WalletTransaction::REASON_GIG_ESCROW,
            'type' => WalletTransaction::TYPE_DEBIT,
            'amount' => 6000,
        ]);
    }

    public function test_a_gig_cannot_be_posted_beyond_the_wage_or_slot_limits(): void
    {
        $poster = $this->member(50000);
        $gigs = $this->service();

        $this->expectException(ValidationException::class);
        $gigs->post($poster, $this->job(['wage_amount' => 50000]));
    }

    public function test_the_escrow_debit_fails_before_a_gig_is_created_when_the_wallet_is_short(): void
    {
        $poster = $this->member(1500);

        try {
            $this->service()->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));
            $this->fail('A poster without the wage bill should not reach the board.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Insufficient', $error->getMessage());
        }

        $this->assertSame(0, Gig::query()->count());
        $this->assertSame(1500, $this->wallet($poster));
    }

    public function test_a_worker_applies_once_and_the_poster_fills_only_the_slots_they_offered(): void
    {
        $poster = $this->member(6000);
        $first = $this->member(0);
        $second = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));

        $asked = $gigs->apply($first, $gig);
        $gigs->accept($asked, $poster);

        $this->assertSame(2000, (int) $asked->refresh()->payout_amount);
        $this->assertSame(1, $gig->refresh()->filled_slots);
        $this->assertSame(Gig::STATUS_OPEN, $gig->status);

        $gigs->accept($gigs->apply($second, $gig), $poster);

        $this->assertSame(Gig::STATUS_WORKING, $gig->refresh()->status);
        $this->assertFalse($gig->isOpenForApplications());

        $stranger = $this->member(0);

        $this->expectException(ValidationException::class);
        $gigs->apply($stranger, $gig);
    }

    public function test_nobody_can_apply_to_their_own_job_or_ask_twice(): void
    {
        $poster = $this->member(6000);
        $gigs = $this->service();
        $gig = $gigs->post($poster, $this->job());

        try {
            $gigs->apply($poster, $gig);
            $this->fail('A poster should not be able to hire themselves.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('You posted this job', $error->getMessage());
        }

        $worker = $this->member(0);
        $gigs->apply($worker, $gig);

        $this->expectException(ValidationException::class);
        $gigs->apply($worker, $gig);
    }

    public function test_releasing_pays_one_wage_out_of_the_hold_and_nothing_else_moves(): void
    {
        $poster = $this->member(6000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 3]));
        $application = $gigs->accept($gigs->apply($worker, $gig), $poster);
        $gigs->markDone($application, $worker);

        $before = $this->supply();
        $paid = $gigs->release($application->refresh(), $poster);

        $this->assertSame(GigApplication::STATUS_RELEASED, $paid->status);
        $this->assertSame(2000, $this->wallet($worker));
        $this->assertSame(4000, $this->clearing()->refresh()->balance);
        $this->assertSame(2000, $gig->refresh()->released_amount);
        $this->assertSame(4000, $gig->heldAmount());
        $this->assertSame($before, $this->supply());
        $this->assertNotNull($paid->wallet_transaction_id);

        // A second tap finds the row already paid and moves no money.
        $again = $gigs->release($paid->refresh(), $poster);

        $this->assertSame(GigApplication::STATUS_RELEASED, $again->status);
        $this->assertSame(2000, $this->wallet($worker));
        $this->assertSame(4000, $this->clearing()->refresh()->balance);
        $this->assertSame(2000, $gig->refresh()->released_amount);
    }

    public function test_a_worker_cannot_be_paid_for_work_that_is_not_marked_done(): void
    {
        $poster = $this->member(6000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job());
        $application = $gigs->accept($gigs->apply($worker, $gig), $poster);

        $this->expectException(ValidationException::class);
        $gigs->release($application, $worker);
    }

    public function test_finishing_then_cancelling_still_pays_the_worker_and_returns_the_rest(): void
    {
        $poster = $this->member(6000);
        $worker = $this->member(0);
        $stranger = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 3]));
        $done = $gigs->markDone($gigs->accept($gigs->apply($worker, $gig), $poster), $worker);
        $gigs->apply($stranger, $gig->refresh());

        $before = $this->supply();
        $closed = $gigs->cancel($gig->refresh(), $poster, 'Rain.');

        $this->assertSame(Gig::STATUS_CLOSED, $closed->status);
        $this->assertSame(Gig::ESCROW_SETTLED, $closed->escrow_status);
        $this->assertSame(2000, $this->wallet($worker->refresh()));
        $this->assertSame(4000, $this->wallet($poster->refresh()));
        $this->assertSame(0, $this->clearing()->refresh()->balance);
        $this->assertSame(GigApplication::STATUS_DECLINED, $closed->applications()->where('worker_user_id', $stranger->id)->value('status'));
        $this->assertSame($before, $this->supply());
        $this->assertSame('Rain.', $closed->close_reason);
        $this->assertNotNull($done->refresh()->released_at);
    }

    public function test_finished_work_pays_itself_when_the_poster_goes_quiet(): void
    {
        $poster = $this->member(4000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));
        $application = $gigs->markDone($gigs->accept($gigs->apply($worker, $gig), $poster), $worker);

        $this->assertSame(0, $gigs->autoRelease());

        $application->forceFill(['work_done_at' => now()->subDays(4)])->save();

        $before = $this->supply();

        $this->assertSame(1, $gigs->autoRelease());
        $this->assertSame(2000, $this->wallet($worker->refresh()));
        $this->assertSame(GigApplication::STATUS_RELEASED, $application->refresh()->status);
        $this->assertSame($before, $this->supply());
    }

    public function test_a_job_whose_day_has_passed_returns_what_was_never_spent(): void
    {
        $poster = $this->member(6000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 3]));
        $gigs->accept($gigs->apply($worker, $gig), $poster);
        $gig->forceFill(['duty_on' => now()->subDays(9)->toDateString()])->save();

        $before = $this->supply();

        $this->assertSame(1, $gigs->expireStale());

        $gig->refresh();
        $this->assertSame(Gig::STATUS_CLOSED, $gig->status);
        $this->assertSame(6000, $gig->released_amount + $gig->refunded_amount);
        $this->assertSame(0, $gig->heldAmount());
        $this->assertSame(0, $this->clearing()->refresh()->balance);
        $this->assertSame($before, $this->supply());
    }

    public function test_a_held_job_returns_its_escrow_when_the_review_says_no(): void
    {
        config(['atutu.jobs.gigs.require_approval' => true]);

        $poster = $this->member(3000);
        $admin = $this->member(0, admin: true);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 1500]));

        $this->assertSame(Gig::STATUS_PENDING, $gig->status);
        $this->assertSame(0, count($this->service()->browse($admin, [])));

        $before = $this->supply();
        $rejected = $gigs->reject($gig, $admin, 'Wage is below the going rate for that area.');

        $this->assertSame(Gig::STATUS_CANCELLED, $rejected->status);
        $this->assertSame(3000, $this->wallet($poster->refresh()));
        $this->assertSame(0, $this->clearing()->refresh()->balance);
        $this->assertSame($before, $this->supply());
        $this->assertSame('Wage is below the going rate for that area.', $rejected->review_note);
    }

    public function test_an_approved_job_goes_live_without_touching_the_money_again(): void
    {
        config(['atutu.jobs.gigs.require_approval' => true]);

        $poster = $this->member(3000);
        $admin = $this->member(0, admin: true);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 1500]));
        $before = $this->supply();

        $live = $gigs->approve($gig->refresh(), $admin);

        $this->assertSame(Gig::STATUS_OPEN, $live->status);
        $this->assertSame(1500, $live->heldAmount());
        $this->assertSame($before, $this->supply());
        $this->assertCount(1, $gigs->browse($poster));
    }

    public function test_the_income_hub_counts_gig_wages_as_work(): void
    {
        $poster = $this->member(4000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));
        $gigs->release($gigs->markDone($gigs->accept($gigs->apply($worker, $gig), $poster), $worker->refresh()), $poster);

        $income = app(IncomeService::class);

        $totals = $income->categoryTotals($worker, now()->subDay());
        $this->assertSame(2000, (int) $totals['work']['amount']);

        $rows = collect($income->opportunities($worker));
        $gigRow = $rows->firstWhere('key', 'gig');

        $this->assertNotNull($gigRow);
        $this->assertSame('gigs', $gigRow['action']);
        $this->assertSame('active', $gigRow['status']);
        $this->assertSame(2000, $gigRow['earned_30d']);
        $this->assertSame(1, $gigRow['payouts_30d']);
    }

    public function test_the_cockpit_asks_the_poster_to_pay_finished_work(): void
    {
        $poster = $this->member(4000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));
        $gigs->markDone($gigs->accept($gigs->apply($worker, $gig), $poster), $worker);

        $cockpit = app(GoService::class);

        $this->assertTrue($cockpit->roles($poster->refresh())['gig_poster']);

        $overview = $cockpit->overview($poster);
        $payRow = collect($overview['actions'])->firstWhere('key', 'gig_pay');

        $this->assertNotNull($payRow);
        $this->assertSame(1, $payRow['count']);
        $this->assertSame('gig-mine', $payRow['screen']);
        $this->assertSame(1, $cockpit->queue($poster));
        $this->assertContains('gigs', array_column($overview['quick'], 'key'));

        // A member with nothing posted is not offered the paying row.
        $this->assertNull(collect($cockpit->overview($worker)['actions'])->firstWhere('key', 'gig_pay'));
    }

    public function test_the_board_is_walkable_over_the_api(): void
    {
        $poster = $this->member(6000);
        $worker = $this->member(0);

        Sanctum::actingAs($poster);

        $created = $this->postJson('/api/v1/gigs', $this->job([
            'title' => 'Shift sacks of charcoal',
            'wage_amount' => 2000,
            'slots' => 2,
        ]))->assertCreated()->assertJsonPath('success', true)
            ->assertJsonPath('data.held_amount', 4000)
            ->json('data');

        Sanctum::actingAs($worker);

        $asked = $this->postJson('/api/v1/gigs/'.$created['id'].'/apply', ['message' => 'I am free all morning.'])
            ->assertCreated()->assertJsonPath('success', true)->json('data');

        $this->getJson('/api/v1/gigs?category=load_carry')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Shift sacks of charcoal');

        $this->getJson('/api/v1/gigs/'.$created['id'])
            ->assertOk()
            ->assertJsonPath('data.my_application.status', 'submitted');

        Sanctum::actingAs($poster);

        $this->postJson('/api/v1/gig-applications/'.$asked['id'].'/accept')->assertOk();
        $this->postJson('/api/v1/gig-applications/'.$asked['id'].'/accept')
            ->assertStatus(422)
            ->assertJsonPath('error.details.application.0', 'That request has already been answered.');

        Sanctum::actingAs($worker);
        $this->postJson('/api/v1/gig-applications/'.$asked['id'].'/done')->assertOk();

        Sanctum::actingAs($poster);
        $this->postJson('/api/v1/gig-applications/'.$asked['id'].'/release')->assertOk();
        $this->postJson('/api/v1/gig-applications/'.$asked['id'].'/rate', ['rating' => 5, 'note' => 'Turned up on time.'])
            ->assertOk();

        $this->getJson('/api/v1/gigs/mine')
            ->assertOk()
            ->assertJsonPath('data.posted.0.released_amount', 2000)
            ->assertJsonPath('data.posted.0.held_amount', 2000);

        Sanctum::actingAs($worker);
        $this->getJson('/api/v1/gigs/mine?as=taken')
            ->assertOk()
            ->assertJsonPath('data.taken.0.status', 'released')
            ->assertJsonPath('data.earned.earned_total', 2000);

        $this->assertSame(2000, $this->wallet($worker->refresh()));
        $this->assertSame(2000, $this->wallet($poster->refresh()));
    }

    public function test_a_worker_cannot_release_their_own_pay_or_a_stranger_answer_a_request(): void
    {
        $poster = $this->member(4000);
        $worker = $this->member(0);
        $gigs = $this->service();

        $gig = $gigs->post($poster, $this->job(['wage_amount' => 2000, 'slots' => 2]));
        $application = $gigs->markDone($gigs->accept($gigs->apply($worker, $gig), $poster), $worker);

        Sanctum::actingAs($worker);
        $this->postJson('/api/v1/gig-applications/'.$application->id.'/release')->assertStatus(422);

        $other = $this->member(4000);
        $otherGig = $gigs->post($other, $this->job());
        $asked = $gigs->apply($worker, $otherGig);

        Sanctum::actingAs($poster);
        $this->postJson('/api/v1/gig-applications/'.$asked->id.'/accept')->assertForbidden();
    }

    private function job(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Help clear the shop after the market',
            'description' => 'Two hours of sweeping and carrying.',
            'category' => Gig::CATEGORY_LOAD,
            'area' => 'Bahan',
            'wage_amount' => 1500,
            'wage_unit' => Gig::WAGE_JOB,
            'slots' => 1,
            'duty_on' => now()->addDay()->toDateString(),
            'starts_at' => '08:00',
        ], $overrides);
    }

    private function member(int $balance, bool $admin = false): User
    {
        $user = User::factory()->create(['is_admin' => $admin]);

        if ($balance > 0) {
            app(WalletService::class)->credit($user, $balance, WalletTransaction::REASON_TOPUP);
        }

        return $user;
    }

    private function service(): GigBoardService
    {
        return app(GigBoardService::class);
    }

    private function wallet(User $user): int
    {
        return (int) Wallet::query()->where('type', Wallet::TYPE_USER)->where('user_id', $user->id)->value('balance');
    }

    private function clearing(): Wallet
    {
        return app(WalletService::class)->system(WalletService::ACCOUNT_GIG_CLEARING);
    }

    /**
     * Everything the platform can pay with, including the negative system side.
     */
    private function supply(): int
    {
        return (int) Wallet::query()->sum('balance');
    }
}
