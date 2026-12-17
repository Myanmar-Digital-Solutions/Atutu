<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Savings\Models\SavingsTransaction;
use App\Modules\Security\Models\AuditLog;
use App\Modules\Shared\Support\AdminRecordDetails;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminRecordDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_opens_a_detail_fragment_for_every_registered_record_type(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ($this->records($admin) as $slug => $case) {
            $response = $this->actingAs($admin)->get($this->url($slug, (int) $case['id'], true));

            $response->assertOk()->assertSee($case['needle'], false);

            // The drawer supplies its own chrome, so the fragment stays bare.
            $response->assertDontSee('record-drawer');
        }
    }

    public function test_record_detail_renders_a_standalone_page_for_a_shared_link(): void
    {
        $admin = User::factory()->admin()->create();
        $donation = $this->donation($admin);

        $this->actingAs($admin)
            ->get($this->url('donation', (int) $donation->id, false))
            ->assertOk()
            ->assertSee('Donation receipt')
            ->assertSee('record-drawer');
    }

    public function test_record_details_are_admin_only(): void
    {
        $member = User::factory()->create();
        $log = AuditLog::query()->create([
            'actor_id' => $member->id,
            'action' => 'auth.login',
            'ip_address' => '127.0.0.1',
        ]);

        $url = $this->url('audit-log', (int) $log->id, false);

        $this->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs($member)->get($url)->assertForbidden();
    }

    public function test_unlisted_record_types_and_missing_rows_are_not_found(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get($this->url('user-tokens', 1, false))->assertNotFound();
        $this->actingAs($admin)->get($this->url('donation', 424242, false))->assertNotFound();
    }

    public function test_record_lists_mark_their_rows_for_the_detail_drawer(): void
    {
        $admin = User::factory()->admin()->create();
        $donation = $this->donation($admin);

        $this->actingAs($admin)
            ->get(route('admin.donations.records'))
            ->assertOk()
            ->assertSee(
                'data-record="'.route('admin.records.show', ['donation', $donation->id]).'"',
                false,
            );
    }

    public function test_detail_fields_only_reveal_the_columns_the_registry_lists(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['name' => 'Daw Hla', 'phone' => '09700000001']);

        $wallet = Wallet::query()->create([
            'user_id' => $member->id,
            'type' => Wallet::TYPE_USER,
            'code' => 'ATT',
            'name' => 'ATT wallet',
            'balance' => 1200,
            'currency' => 'ATT',
            'status' => Wallet::STATUS_ACTIVE,
        ]);

        $transaction = WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $member->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_TOPUP,
            'amount' => 1200,
            'currency' => 'ATT',
            'balance_after' => 1200,
            'description' => 'Top-up from the teller counter',
        ]);

        $detail = AdminRecordDetails::show('wallet-transaction', (int) $transaction->id);

        $this->assertNotNull($detail);
        $this->assertSame('Wallet ledger entry', $detail['name']);
        $this->assertContains('Top-up from the teller counter', array_column($detail['fields'], 'value'));
        $this->assertArrayNotHasKey('password', array_column($detail['fields'], 'label'));
    }

    /**
     * @return array<string, array{id: int, needle: string}>
     */
    private function records(User $admin): array
    {
        return [
            'donation' => [
                'id' => $this->donation($admin)->id,
                'needle' => 'DT-2500',
            ],
            'wallet-transaction' => [
                'id' => $this->walletTransaction($admin)->id,
                'needle' => 'Counter credit for the demo drive',
            ],
            'loyalty-transaction' => [
                'id' => $this->loyaltyTransaction($admin)->id,
                'needle' => 'Welcome points',
            ],
            'savings-transaction' => [
                'id' => $this->savingsTransaction($admin)->id,
                'needle' => 'First deposit',
            ],
            'audit-log' => [
                'id' => AuditLog::query()->create([
                    'actor_id' => $admin->id,
                    'action' => 'admin.record_probe',
                    'subject_type' => Donation::class,
                    'subject_id' => 1,
                    'ip_address' => '127.0.0.1',
                    'user_agent' => 'Atutu test runner',
                    'metadata' => ['route' => 'admin.records.show'],
                ])->id,
                'needle' => 'admin.record_probe',
            ],
            'moment-reaction' => [
                'id' => MomentReaction::query()->create([
                    'moment_id' => Moment::query()->create([
                        'user_id' => $admin->id,
                        'body' => 'Reactions should open their own detail',
                        'visibility' => Moment::VISIBILITY_PUBLIC,
                    ])->id,
                    'user_id' => $admin->id,
                    'type' => 'love',
                ])->id,
                'needle' => 'Love · Moment',
            ],
        ];
    }

    private function donation(User $admin): Donation
    {
        $campaign = DonationCampaign::query()->create([
            'title' => 'Clean water',
            'slug' => 'clean-water-'.$admin->id,
            'organization' => 'Mingalar Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 10000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        return Donation::query()->create([
            'reference' => 'DT-2500',
            'donation_campaign_id' => $campaign->id,
            'user_id' => $admin->id,
            'amount' => 2500,
            'currency' => 'ATT',
            'message' => 'For the village wells',
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);
    }

    private function walletTransaction(User $admin): WalletTransaction
    {
        $wallet = Wallet::query()->create([
            'user_id' => $admin->id,
            'type' => Wallet::TYPE_USER,
            'code' => 'ATT',
            'balance' => 700,
            'currency' => 'ATT',
            'status' => Wallet::STATUS_ACTIVE,
        ]);

        return WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $admin->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_TOPUP,
            'amount' => 700,
            'currency' => 'ATT',
            'balance_after' => 700,
            'description' => 'Counter credit for the demo drive',
        ]);
    }

    private function loyaltyTransaction(User $admin): LoyaltyTransaction
    {
        return LoyaltyTransaction::query()->create([
            'user_id' => $admin->id,
            'points' => 40,
            'balance_after' => 40,
            'reason' => LoyaltyTransaction::REASON_EARNED,
            'source' => LoyaltyTransaction::SOURCE_ORDER,
            'source_id' => 88,
            'note' => 'Welcome points',
            'created_at' => now(),
        ]);
    }

    private function savingsTransaction(User $admin): SavingsTransaction
    {
        $plan = SavingsPlan::query()->create([
            'code' => 'flexi-'.$admin->id,
            'name' => 'Flexi saver',
            'type' => SavingsPlan::TYPE_FLEXI,
            'interest_basis' => SavingsPlan::BASIS_ANNUAL,
            'interest_bps' => 500,
        ]);

        $account = SavingsAccount::query()->create([
            'number' => 'SV-'.$admin->id,
            'user_id' => $admin->id,
            'savings_plan_id' => $plan->id,
            'name' => 'First savings book',
            'interest_basis' => SavingsPlan::BASIS_ANNUAL,
            'interest_bps' => 500,
            'currency' => 'ATT',
            'opened_at' => now(),
        ]);

        return SavingsTransaction::query()->create([
            'savings_account_id' => $account->id,
            'user_id' => $admin->id,
            'type' => SavingsTransaction::TYPE_DEPOSIT,
            'amount' => 50000,
            'balance_after' => 50000,
            'description' => 'First deposit',
        ]);
    }

    private function url(string $slug, int $id, bool $fragment): string
    {
        $params = ['record' => $slug, 'id' => $id];

        if ($fragment) {
            $params['fragment'] = 1;
        }

        return route('admin.records.show', $params);
    }
}
