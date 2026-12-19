<?php

namespace Tests\Feature;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Models\LegalUpdate;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LegalModuleTest extends TestCase
{
    use RefreshDatabase;

    private function fund(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP, null, 'Top up');
    }

    private function balance(User $user): int
    {
        return app(WalletService::class)->summary($user)['balance'];
    }

    private function lawyer(): User
    {
        $lawyer = User::factory()->create();

        HireProfile::query()->create([
            'user_id' => $lawyer->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_LAWYER,
            'headline' => 'Advocate, district court',
            'hourly_rate' => 15000,
            'experience_years' => 9,
            'service_radius_km' => 30,
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        return $lawyer;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function openMatter(User $client, User $lawyer, array $overrides = []): LegalMatter
    {
        Sanctum::actingAs($client);

        $this->postJson('/api/v1/legal/matters', array_merge([
            'lawyer_id' => $lawyer->id,
            'kind' => 'land',
            'title' => 'Dispute over the family plot in Hlegu',
            'summary' => 'A neighbour erected a fence over the boundary shown on our form 7.',
            'forum' => 'Hlegu Township Civil Court',
            'fee' => 5000,
        ], $overrides))->assertCreated();

        return LegalMatter::query()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function log(User $actor, LegalMatter $matter, array $overrides = []): TestResponse
    {
        Sanctum::actingAs($actor);

        return $this->postJson('/api/v1/legal/matters/'.$matter->id.'/updates', array_merge([
            'kind' => 'note',
            'body' => 'Collected the boundary documents from the survey office.',
        ], $overrides));
    }

    public function test_meta_describes_the_matter_kinds_and_respects_the_kill_switch(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $meta = $this->getJson('/api/v1/legal/meta')
            ->assertOk()
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.fee.min', 1000)
            ->assertJsonPath('data.statuses', LegalMatter::STATUSES)
            ->json('data');

        $this->assertCount(10, $meta['categories']);
        $this->assertSame('Civil dispute', collect($meta['categories'])->firstWhere('slug', 'civil')['name']);
        $this->assertTrue(collect($meta['categories'])->firstWhere('slug', 'land')['requires_court']);
        $this->assertFalse(collect($meta['categories'])->firstWhere('slug', 'advice')['requires_court']);

        config(['atutu.legal.enabled' => false]);

        $this->getJson('/api/v1/legal/mine')->assertNotFound();
    }

    public function test_only_an_approved_lawyer_may_hold_a_matter(): void
    {
        $client = User::factory()->create();
        $this->fund($client, 20000);

        $member = User::factory()->create();

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $member->id,
            'kind' => 'land',
            'title' => 'Boundary dispute',
            'fee' => 5000,
        ])->assertStatus(422);

        $pending = User::factory()->create();
        HireProfile::query()->create([
            'user_id' => $pending->id,
            'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
            'profession' => HireProfile::PROFESSION_LAWYER,
            'headline' => 'Advocate, waiting for the badge',
            'status' => HireProfile::STATUS_PENDING,
        ]);

        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $pending->id,
            'kind' => 'land',
            'title' => 'Boundary dispute',
            'fee' => 5000,
        ])->assertStatus(422);

        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $client->id,
            'kind' => 'land',
            'title' => 'Hiring myself',
            'fee' => 5000,
        ])->assertStatus(422);

        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $member->id,
            'kind' => 'ghost',
            'title' => 'Unknown kind',
            'fee' => 5000,
        ])->assertStatus(422);

        $this->assertSame(0, LegalMatter::query()->count());
        $this->assertSame(20000, $this->balance($client));
    }

    public function test_opening_a_matter_escrows_the_retainer_and_notifies_the_lawyer(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);

        $matter = $this->openMatter($client, $lawyer);

        $this->assertSame(15000, $this->balance($client));
        $this->assertSame(0, $this->balance($lawyer));
        $this->assertSame(LegalMatter::STATUS_OPEN, $matter->status);
        $this->assertSame('MMK', $matter->currency);
        $this->assertTrue($matter->hasHeldFee());
        $this->assertMatchesRegularExpression('/^LM-\d{6}[A-Z0-9]{8}$/', $matter->number);

        $escrow = WalletTransaction::query()
            ->where('user_id', $client->id)
            ->where('reason', WalletTransaction::REASON_LEGAL_FEE_ESCROW)
            ->firstOrFail();

        $this->assertSame(WalletTransaction::TYPE_DEBIT, $escrow->type);
        $this->assertSame(5000, (int) $escrow->amount);
        $this->assertSame(LegalMatter::class, $escrow->reference_type);
        $this->assertSame($matter->id, (int) $escrow->reference_id);
        $this->assertSame((int) $escrow->id, (int) $matter->fee_transaction_id);

        $this->assertTrue(
            UserNotification::query()
                ->where('user_id', $lawyer->id)
                ->where('type', 'legal.opened')
                ->exists(),
        );

        Sanctum::actingAs($client);
        $this->getJson('/api/v1/legal/matters/'.$matter->id)
            ->assertOk()
            ->assertJsonPath('data.matter.fee.held', true)
            ->assertJsonPath('data.matter.fee.paid', false)
            ->assertJsonPath('data.matter.side', 'client')
            ->assertJsonPath('data.matter.kind_label', 'Land and property')
            ->assertJsonPath('data.matter.requires_court', true)
            ->assertJsonPath('data.matter.can.log', true)
            ->assertJsonPath('data.matter.can.close', false);
    }

    public function test_a_matter_below_the_minimum_fee_is_rejected_and_pro_bono_holds_nothing(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $lawyer->id,
            'kind' => 'advice',
            'title' => 'A retainer too small to hold',
            'fee' => 500,
        ])->assertStatus(422);

        $matter = $this->openMatter($client, $lawyer, ['kind' => 'advice', 'fee' => 0]);

        $this->assertSame(20000, $this->balance($client));
        $this->assertFalse($matter->hasHeldFee());
        $this->assertNull($matter->fee_transaction_id);

        Sanctum::actingAs($client);
        $this->getJson('/api/v1/legal/matters/'.$matter->id)
            ->assertOk()
            ->assertJsonPath('data.matter.fee.amount', 0)
            ->assertJsonPath('data.matter.fee.held', false)
            ->assertJsonPath('data.matter.requires_court', false);
    }

    public function test_the_diary_gates_filings_and_hearings_to_the_lawyer(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);
        $matter = $this->openMatter($client, $lawyer);

        $this->log($client, $matter)->assertCreated()
            ->assertJsonPath('data.update.kind', LegalUpdate::KIND_NOTE);

        $this->log($client, $matter, [
            'kind' => 'filing',
            'body' => 'Filing the plaint myself.',
        ])->assertStatus(422);

        $this->log($client, $matter, [
            'kind' => 'hearing',
            'body' => 'Listing on the 14th.',
            'court' => 'Hlegu Township Civil Court',
            'hearing_at' => now()->addDays(7)->toIso8601String(),
            'appearance' => 'in_person',
        ])->assertStatus(422);

        $this->assertSame(1, (int) $matter->fresh()->updates_count);

        $this->log($lawyer, $matter, [
            'kind' => 'filing',
            'body' => 'Filed the plaint with the register.',
            'court' => 'Hlegu Township Civil Court',
            'court_case_number' => 'CC/118/2026',
        ])->assertCreated();

        $this->assertDatabaseHas('legal_matters', [
            'id' => $matter->id,
            'court_case_number' => 'CC/118/2026',
        ]);

        $hearing = now()->addDays(9)->startOfMinute();

        $this->log($lawyer, $matter, [
            'kind' => 'hearing',
            'body' => 'Evidence recording begins.',
            'court' => 'Hlegu Township Civil Court, bench 3',
            'hearing_at' => $hearing->toIso8601String(),
            'appearance' => 'in_person',
        ])->assertCreated()
            ->assertJsonPath('data.matter.status', LegalMatter::STATUS_HEARING)
            ->assertJsonPath('data.matter.next_hearing_at', $hearing->toIso8601String());

        $this->assertSame(LegalMatter::STATUS_HEARING, $matter->fresh()->status);
        $this->assertSame(3, (int) $matter->fresh()->updates_count);

        $this->assertTrue(
            UserNotification::query()
                ->where('user_id', $client->id)
                ->where('type', 'legal.hearing')
                ->exists(),
        );

        $this->log($lawyer, $matter, [
            'kind' => 'hearing',
            'body' => 'No court given.',
            'hearing_at' => now()->addDays(3)->toIso8601String(),
        ])->assertStatus(422);

        $this->log($lawyer, $matter, [
            'kind' => 'hearing',
            'body' => 'A hearing in the past.',
            'court' => 'Hlegu Township Civil Court',
            'hearing_at' => now()->subDay()->toIso8601String(),
            'appearance' => 'in_person',
        ])->assertStatus(422);

        Sanctum::actingAs($lawyer);
        $diary = $this->getJson('/api/v1/legal/matters/'.$matter->id)
            ->assertOk()
            ->assertJsonPath('data.matter.side', 'lawyer')
            ->assertJsonPath('data.matter.can.schedule', true)
            ->assertJsonPath('data.matter.can.close', true)
            ->json('data.matter.updates');

        $this->assertCount(3, $diary);
        $this->assertSame(['hearing', 'filing', 'note'], array_column($diary, 'kind'));
    }

    public function test_closing_a_matter_releases_the_retainer_to_the_lawyer(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);
        $matter = $this->openMatter($client, $lawyer);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_JUDGED,
            'outcome' => 'Judgement for the client; the fence comes down.',
        ])->assertStatus(403);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_WITHDRAWN,
            'outcome' => 'Trying to withdraw from the lawyer side.',
        ])->assertStatus(422);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_JUDGED,
            'outcome' => '',
        ])->assertStatus(422);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_JUDGED,
            'outcome' => 'Judgement for the client; the fence comes down.',
        ])->assertOk()
            ->assertJsonPath('data.matter.status', LegalMatter::STATUS_JUDGED)
            ->assertJsonPath('data.matter.fee.held', false)
            ->assertJsonPath('data.matter.fee.paid', true)
            ->assertJsonPath('data.matter.can.close', false);

        $this->assertSame(15000, $this->balance($client));
        $this->assertSame(5000, $this->balance($lawyer));

        $payout = WalletTransaction::query()
            ->where('user_id', $lawyer->id)
            ->where('reason', WalletTransaction::REASON_LEGAL_FEE_PAID)
            ->firstOrFail();

        $this->assertSame(WalletTransaction::TYPE_CREDIT, $payout->type);
        $this->assertSame(5000, (int) $payout->amount);

        $closed = $matter->fresh();
        $this->assertNotNull($closed->closed_at);
        $this->assertNotNull($closed->fee_released_at);
        $this->assertFalse($closed->hasHeldFee());
        $this->assertSame(1, (int) $closed->updates_count);
        $this->assertDatabaseHas('legal_updates', [
            'legal_matter_id' => $closed->id,
            'author_id' => $lawyer->id,
            'kind' => LegalUpdate::KIND_OUTCOME,
        ]);

        $this->assertTrue(
            UserNotification::query()
                ->where('user_id', $client->id)
                ->where('type', 'legal.closed')
                ->exists(),
        );

        $this->log($lawyer, $closed, ['body' => 'Trying to write after judgement.'])->assertStatus(422);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$closed->id.'/close', [
            'status' => LegalMatter::STATUS_CLOSED,
            'outcome' => 'Closing it twice.',
        ])->assertStatus(422);

        $this->assertSame(5000, $this->balance($lawyer));
    }

    public function test_withdrawing_a_matter_returns_the_retainer_to_the_client(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);
        $matter = $this->openMatter($client, $lawyer);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/withdraw', [
            'reason' => 'The lawyer walking away.',
        ])->assertStatus(403);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/withdraw', [
            'reason' => 'We settled next door without the court.',
        ])->assertOk()
            ->assertJsonPath('data.matter.status', LegalMatter::STATUS_WITHDRAWN)
            ->assertJsonPath('data.matter.fee.held', false)
            ->assertJsonPath('data.matter.fee.refunded', true);

        $this->assertSame(20000, $this->balance($client));
        $this->assertSame(0, $this->balance($lawyer));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $client->id,
            'reason' => WalletTransaction::REASON_LEGAL_FEE_REFUND,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount' => 5000,
        ]);

        $withdrawn = $matter->fresh();
        $this->assertTrue($withdrawn->isFinal());
        $this->assertDatabaseHas('legal_updates', [
            'legal_matter_id' => $withdrawn->id,
            'author_id' => $client->id,
            'kind' => LegalUpdate::KIND_OUTCOME,
        ]);

        $this->assertTrue(
            UserNotification::query()
                ->where('user_id', $lawyer->id)
                ->where('type', 'legal.closed')
                ->exists(),
        );

        $this->log($client, $withdrawn, ['body' => 'Writing after withdrawing.'])->assertStatus(422);
    }

    public function test_a_pro_bono_close_moves_no_money(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);
        $matter = $this->openMatter($client, $lawyer, ['kind' => 'advice', 'fee' => 0]);

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_CLOSED,
            'outcome' => 'Advice given, nothing owed.',
        ])->assertOk();

        $this->assertSame(20000, $this->balance($client));
        $this->assertSame(0, $this->balance($lawyer));
        $this->assertFalse(
            WalletTransaction::query()->where('reason', WalletTransaction::REASON_LEGAL_FEE_PAID)->exists(),
        );
    }

    public function test_a_matter_cannot_open_without_the_funds_to_hold_the_retainer(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 1000);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $lawyer->id,
            'kind' => 'civil',
            'title' => 'A retainer I cannot cover',
            'fee' => 5000,
        ])->assertStatus(422)
            ->assertJsonPath('error.details.wallet.0', 'Insufficient wallet balance.');

        $this->assertSame(0, LegalMatter::query()->count());
        $this->assertSame(1000, $this->balance($client));
    }

    public function test_case_files_are_visible_only_to_the_lawyer_and_the_client(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);
        $matter = $this->openMatter($client, $lawyer);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);

        $this->getJson('/api/v1/legal/matters/'.$matter->id)->assertNotFound();
        $this->log($stranger, $matter)->assertNotFound();

        Sanctum::actingAs($stranger);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_CLOSED,
            'outcome' => 'Shutting someone else\'s case.',
        ])->assertStatus(403);

        Sanctum::actingAs($stranger);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/withdraw', [
            'reason' => 'Withdrawing someone else\'s matter.',
        ])->assertStatus(403);

        $this->assertSame(LegalMatter::STATUS_OPEN, $matter->fresh()->status);
        $this->assertSame(15000, $this->balance($client));
    }

    public function test_mine_lists_only_the_viewers_own_matters(): void
    {
        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $other = User::factory()->create();
        $this->fund($client, 20000);
        $this->fund($other, 20000);

        $land = $this->openMatter($client, $lawyer);
        $family = $this->openMatter($other, $lawyer, ['kind' => 'family', 'title' => 'Custody arrangement']);

        Sanctum::actingAs($client);
        $list = $this->getJson('/api/v1/legal/mine')
            ->assertOk()
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.next_before_id', null)
            ->json();

        $rows = $list['data'];

        $this->assertSame([$land->id], array_column($rows, 'id'));
        $this->assertNull($rows[0]['updates']);

        Sanctum::actingAs($lawyer);
        $mine = $this->getJson('/api/v1/legal/mine?role=lawyer')->assertOk()->json('data');

        $this->assertEqualsCanonicalizing([$land->id, $family->id], array_column($mine, 'id'));

        Sanctum::actingAs($lawyer);
        $filtered = $this->getJson('/api/v1/legal/mine?kind=family&q=Custody&status=active')
            ->assertOk()
            ->assertJsonPath('meta.has_more', false)
            ->json('data');

        $this->assertSame([$family->id], array_column($filtered, 'id'));

        Sanctum::actingAs($lawyer);
        $this->assertSame([], $this->getJson('/api/v1/legal/mine?role=client')->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/legal/mine?status=judged')->json('data'));

        Sanctum::actingAs($other);
        $opened = $this->getJson('/api/v1/legal/mine?status=open')->json('data');
        $this->assertSame([$family->id], array_column($opened, 'id'));

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$family->id.'/close', [
            'status' => LegalMatter::STATUS_SETTLED,
            'outcome' => 'Both parents signed the arrangement.',
        ])->assertOk();

        Sanctum::actingAs($lawyer);
        $this->assertSame([$land->id], array_column($this->getJson('/api/v1/legal/mine?status=active')->json('data'), 'id'));
    }

    public function test_the_matter_cap_stops_a_client_flooding_one_lawyer(): void
    {
        config(['atutu.legal.max_open_matters' => 2]);

        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);

        $this->openMatter($client, $lawyer, ['title' => 'First boundary matter']);
        $this->openMatter($client, $lawyer, ['title' => 'Second boundary matter']);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $lawyer->id,
            'kind' => 'land',
            'title' => 'Third one',
            'fee' => 1000,
        ])->assertStatus(422);

        $this->assertSame(2, LegalMatter::query()->where('client_id', $client->id)->count());
    }

    public function test_fee_bounds_are_enforced_and_a_final_matter_refuses_a_second_money_move(): void
    {
        config(['atutu.legal.fee_min' => 1000, 'atutu.legal.fee_max' => 9000]);

        $lawyer = $this->lawyer();
        $client = User::factory()->create();
        $this->fund($client, 20000);

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $lawyer->id,
            'kind' => 'land',
            'title' => 'A retainer above the ceiling',
            'fee' => 9001,
        ])->assertStatus(422);

        $this->postJson('/api/v1/legal/matters', [
            'lawyer_id' => $lawyer->id,
            'kind' => 'land',
            'title' => 'A negative retainer',
            'fee' => -1,
        ])->assertStatus(422);

        $this->assertSame(0, LegalMatter::query()->count());
        $this->assertSame(20000, $this->balance($client));

        $matter = $this->openMatter($client, $lawyer, ['fee' => 9000]);

        $this->assertSame(9000, (int) $matter->fee);
        $this->assertSame(11000, $this->balance($client));

        Sanctum::actingAs($lawyer);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/close', [
            'status' => LegalMatter::STATUS_CLOSED,
            'outcome' => 'The retainer was earned and the file is closed.',
        ])->assertOk();

        $this->assertSame(11000, $this->balance($client));
        $this->assertSame(9000, $this->balance($lawyer));

        Sanctum::actingAs($client);
        $this->postJson('/api/v1/legal/matters/'.$matter->id.'/withdraw', [
            'reason' => 'Trying to pull back a closed matter.',
        ])->assertStatus(422);

        $this->assertSame(11000, $this->balance($client));
        $this->assertSame(9000, $this->balance($lawyer));
        $this->assertSame(1, WalletTransaction::query()
            ->where('user_id', $lawyer->id)
            ->where('reason', WalletTransaction::REASON_LEGAL_FEE_PAID)
            ->count());
        $this->assertSame(0, WalletTransaction::query()
            ->where('user_id', $client->id)
            ->where('reason', WalletTransaction::REASON_LEGAL_FEE_REFUND)
            ->count());
    }
}
