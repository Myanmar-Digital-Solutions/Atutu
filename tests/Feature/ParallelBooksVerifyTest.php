<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Party;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\GoldPos\Models\Branch;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `books:verify` is the standing runtime guard for the value books that live
 * beside the wallet ledger on purpose (loyalty points, game rewards, pawn
 * loans, COD cash). Each lane proves the same contract in two halves: the book
 * verifies green while its columns agree with its own history, and the moment
 * they drift the command fails.
 */
class ParallelBooksVerifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_untouched_database_verifies_green(): void
    {
        $this->artisan('books:verify')->assertExitCode(0);
    }

    public function test_a_points_account_must_equal_the_net_of_its_transactions(): void
    {
        $member = User::factory()->create();
        $loyalty = app(LoyaltyService::class);

        $loyalty->credit($member, 120, LoyaltyTransaction::REASON_EARNED);
        $loyalty->debit($member, 30, LoyaltyTransaction::REASON_REDEEMED);

        $this->artisan('books:verify')->assertExitCode(0);

        LoyaltyAccount::query()->where('user_id', $member->id)->update(['points_balance' => 999]);

        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_lifetime_points_must_equal_the_sum_of_the_earned_rows(): void
    {
        $member = User::factory()->create();
        app(LoyaltyService::class)->credit($member, 50, LoyaltyTransaction::REASON_EARNED);

        LoyaltyAccount::query()->where('user_id', $member->id)->update(['lifetime_points' => 5000]);

        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_a_game_reward_row_must_agree_with_the_score_that_earned_it(): void
    {
        $score = $this->score(GameScore::STATUS_VERIFIED, rewardPoints: 10);

        app(LoyaltyService::class)->creditWithSource(
            User::query()->findOrFail($score->user_id),
            10,
            LoyaltyTransaction::REASON_EARNED,
            LoyaltyTransaction::SOURCE_GAMES_SCORE,
            (int) $score->id,
        );

        $this->artisan('books:verify')->assertExitCode(0);

        // The score remembers a reward the points row never paid.
        $score->forceFill(['reward_points' => 50])->save();

        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_a_score_that_was_refused_may_carry_no_points_row(): void
    {
        $score = $this->score(GameScore::STATUS_REJECTED, rewardPoints: 0);

        app(LoyaltyService::class)->creditWithSource(
            User::query()->findOrFail($score->user_id),
            10,
            LoyaltyTransaction::REASON_EARNED,
            LoyaltyTransaction::SOURCE_GAMES_SCORE,
            (int) $score->id,
        );

        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_pawn_repayment_columns_must_match_the_payment_rows(): void
    {
        $pawn = $this->pawn(principalRepaid: 500);

        PawnPayment::query()->create([
            'workspace_id' => $pawn->workspace_id,
            'pawn_id' => $pawn->id,
            'kind' => PawnPayment::KIND_PRINCIPAL,
            'amount' => 500,
            'occurred_on' => now()->toDateString(),
            'payment_method' => 'cash',
        ]);

        $this->artisan('books:verify')->assertExitCode(0);

        $pawn->forceFill(['principal_repaid' => 0])->save();

        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_cod_fields_must_agree_with_the_parcel(): void
    {
        $delivery = $this->delivery(paymentMethod: 'cod', status: Delivery::STATUS_DELIVERED, codCollectedAt: now(), codAmount: 2500);

        $this->artisan('books:verify')->assertExitCode(0);

        // A delivered COD parcel with no recorded collection is unaccounted cash.
        $delivery->forceFill(['cod_collected_at' => null])->save();
        $this->artisan('books:verify')->assertExitCode(1);

        // A collection that does not equal the fee is a fumbled record.
        $delivery->forceFill(['cod_collected_at' => now(), 'cod_amount' => 2400])->save();
        $this->artisan('books:verify')->assertExitCode(1);

        // A parcel paid another way carries no COD fields at all.
        $delivery->forceFill(['payment_method' => 'cash', 'cod_amount' => 2400, 'cod_collected_at' => now()])->save();
        $this->artisan('books:verify')->assertExitCode(1);
    }

    public function test_a_journal_entry_must_post_the_same_total_on_both_sides(): void
    {
        $account = $this->account();

        $journal = Journal::query()->create([
            'workspace_id' => $account->workspace_id,
            'posted_on' => now()->toDateString(),
            'source' => 'manual',
        ]);

        JournalLine::query()->create(['journal_id' => $journal->id, 'account_id' => $account->id, 'debit' => 100, 'credit' => 0]);
        JournalLine::query()->create(['journal_id' => $journal->id, 'account_id' => $account->id, 'debit' => 0, 'credit' => 100]);

        $this->artisan('books:verify')->assertExitCode(0);

        JournalLine::query()->create(['journal_id' => $journal->id, 'account_id' => $account->id, 'debit' => 0, 'credit' => 50]);

        $this->artisan('books:verify')->assertExitCode(1);
    }

    private function score(string $status, int $rewardPoints): GameScore
    {
        $player = User::factory()->create();

        $game = Game::query()->create([
            'slug' => 'verify-lane-'.uniqid(),
            'name' => 'Verify Lane Game',
        ]);

        return GameScore::query()->create([
            'game_id' => $game->id,
            'user_id' => $player->id,
            'metric' => 'points',
            'value' => 100,
            'status' => $status,
            'reward_points' => $rewardPoints,
        ]);
    }

    private function pawn(int $principalRepaid): Pawn
    {
        $workspace = $this->workspace();

        $branch = Branch::query()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Counter',
            'code' => 'C-'.uniqid(),
        ]);

        $party = Party::query()->create([
            'workspace_id' => $workspace->id,
            'kind' => Party::KIND_CUSTOMER,
            'identifier' => 'VP-'.uniqid(),
            'name' => 'Verify Lane Patron',
        ]);

        return Pawn::query()->create([
            'workspace_id' => $workspace->id,
            'branch_id' => $branch->id,
            'party_id' => $party->id,
            'number' => 'P-'.uniqid(),
            'description' => 'A pledge on the verify lane.',
            'fineness' => 999,
            'principal' => 1000,
            'principal_repaid' => $principalRepaid,
            'start_on' => now()->toDateString(),
            'due_on' => now()->addMonths(3)->toDateString(),
        ]);
    }

    private function delivery(
        string $paymentMethod,
        string $status,
        ?\Illuminate\Support\Carbon $codCollectedAt,
        ?int $codAmount,
    ): Delivery {
        return Delivery::query()->create([
            'user_id' => User::factory()->create()->id,
            'code' => 'VL-'.strtoupper(uniqid()),
            'courier' => 'verify-express',
            'courier_name' => 'Verify Express',
            'service' => 'standard',
            'service_label' => 'Standard',
            'status' => $status,
            'pickup_name' => 'Sender',
            'pickup_phone' => '09',
            'pickup_address' => 'First Street',
            'dropoff_name' => 'Recipient',
            'dropoff_phone' => '09',
            'dropoff_address' => 'Second Street',
            'parcel_type' => 'parcel',
            'size' => 'small',
            'fee' => 2500,
            'payment_method' => $paymentMethod,
            'cod_amount' => $codAmount,
            'cod_collected_at' => $codCollectedAt,
        ]);
    }

    private function account(): Account
    {
        $workspace = $this->workspace();

        return Account::query()->create([
            'workspace_id' => $workspace->id,
            'code' => 'VL'.uniqid(),
            'name' => 'Verify Lane Cash',
            'type' => Account::TYPE_ASSET,
            'normal_balance' => Account::DEBIT,
        ]);
    }

    private function workspace(): SuiteWorkspace
    {
        return SuiteWorkspace::query()->create([
            'name' => 'Verify Lane Counter',
            'slug' => 'verify-lane-'.uniqid(),
            'category' => 'retail',
            'owner_id' => User::factory()->create()->id,
        ]);
    }
}
