<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PointBidDisputeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{seller: User, buyer: User, transaction: PointBidPrivateTransaction}
     */
    private function settledDeal(): array
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        $listing = MarketplaceListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Disputed lens '.Str::random(6),
            'slug' => 'disputed-lens-'.Str::lower(Str::random(10)),
            'description' => 'Sold through a Buy Now auction.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'sale_mode' => MarketplaceListing::MODE_PRIVATE,
            'category' => MarketplaceListing::CATEGORY_PHONES,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
            'price' => 1000000,
            'currency' => 'ATT',
            'quantity' => 1,
            'location' => 'Yangon',
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'expires_at' => now()->addDays(30),
        ]);

        Sanctum::actingAs($seller);
        $auctionId = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/auctions", [
            'starting_bid' => 100000,
            'min_increment' => 10000,
            'buy_now_price' => 500000,
            'ends_at' => now()->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        app(WalletService::class)->credit($buyer, 1000000, WalletTransaction::REASON_TOPUP);

        Sanctum::actingAs($buyer);
        $transactionId = (int) $this->postJson("/api/v1/pointbid/auctions/{$auctionId}/buy-now")
            ->assertCreated()
            ->json('data.id');

        return [
            'seller' => $seller,
            'buyer' => $buyer,
            'transaction' => PointBidPrivateTransaction::query()->findOrFail($transactionId),
        ];
    }

    private function balance(User $user): int
    {
        return (int) app(WalletService::class)->summary($user)['balance'];
    }

    private function systemBalance(string $account): int
    {
        return (int) app(WalletService::class)->system($account)->refresh()->balance;
    }

    private function openDispute(User $opener, PointBidPrivateTransaction $transaction): int
    {
        Sanctum::actingAs($opener);

        return (int) $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'The shutter was stuck on every frame, nothing like the listing said.',
        ])->assertCreated()->json('data.id');
    }

    public function test_only_a_settled_party_can_open_a_dispute_and_trust_sinks(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $transaction = $deal['transaction'];
        $stranger = User::factory()->create();

        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/dispute")->assertForbidden();
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'Trying to dispute a deal I was never part of.',
        ])->assertForbidden();

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/dispute")
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.can_open', true);

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => 'broken_promise',
            'description' => 'An invented reason should never reach the queue.',
        ])->assertUnprocessable()->assertJsonPath('error.details.reason.0', 'The selected reason is invalid.');

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'Too short.',
        ])->assertUnprocessable()->assertJsonPath('error.details.description.0', 'The description field must be at least 20 characters.');

        $transaction->forceFill(['status' => PointBidPrivateTransaction::STATUS_AWAITING])->save();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'This deal was never confirmed, so it cannot be disputed.',
        ])->assertUnprocessable()->assertJsonPath('error.details.transaction.0', 'Only settled deals can be disputed.');

        $transaction->forceFill(['status' => PointBidPrivateTransaction::STATUS_CONFIRMED])->save();

        $disputeId = $this->openDispute($buyer, $transaction);

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/dispute")
            ->assertOk()
            ->assertJsonPath('meta.can_open', false)
            ->assertJsonPath('data.id', $disputeId);

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'A second dispute on the same settled deal.',
        ])->assertUnprocessable()->assertJsonPath('error.details.transaction.0', 'This deal already has a dispute on record.');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $seller->id,
            'type' => 'pointbid.dispute_opened',
        ]);

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/trust/{$seller->id}")
            ->assertOk()
            ->assertJsonPath('data.open_disputes', 1)
            ->assertJsonPath('data.score', 46);
    }

    public function test_the_dispute_window_closes_thirty_days_after_the_deal_settled(): void
    {
        $deal = $this->settledDeal();
        $transaction = $deal['transaction'];

        $transaction->forceFill(['confirmed_at' => now()->subDays(31)])->save();

        Sanctum::actingAs($deal['buyer']);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/dispute")
            ->assertOk()
            ->assertJsonPath('meta.can_open', false);

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/disputes", [
            'reason' => PointBidDispute::REASONS[0],
            'description' => 'Far too late for the buyer to raise a complaint now.',
        ])->assertUnprocessable();

        $this->assertSame(0, PointBidDispute::query()->count());
    }

    public function test_both_sides_add_public_messages_but_internal_notes_stay_with_moderators(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $admin = User::factory()->admin()->create();

        $disputeId = $this->openDispute($buyer, $deal['transaction']);

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/disputes/{$disputeId}/messages", [
            'body' => 'The lens was tested before I listed it, here is the receipt.',
            'internal' => true,
        ])->assertCreated()->assertJsonPath('data.internal', false);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $buyer->id,
            'type' => 'pointbid.dispute_message',
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/notes", [
            'body' => 'Asked the seller for the warranty paperwork.',
        ])->assertCreated()->assertJsonPath('data.internal', true);

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.0.internal', false)
            ->assertJsonMissingPath('data.resolution_note')
            ->assertJsonPath('data.is_opener', true);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/pointbid/disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonCount(3, 'data.messages');

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/pointbid/disputes/{$disputeId}")->assertForbidden();
        $this->postJson("/api/v1/pointbid/disputes/{$disputeId}/messages", [
            'body' => 'Muscling into someone else argument.',
        ])->assertForbidden();
    }

    public function test_a_full_refund_claws_the_payout_back_from_the_seller_and_the_commission_from_the_platform(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $admin = User::factory()->admin()->create();
        $wallets = app(WalletService::class);

        $this->assertSame(500000, $this->balance($buyer));
        $this->assertSame(475000, $this->balance($seller));
        $this->assertSame(25000, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_POINTBID_CLEARING));

        $disputeId = $this->openDispute($buyer, $deal['transaction']);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/claim")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/claim")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidDispute::STATUS_UNDER_REVIEW);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $seller->id,
            'type' => 'pointbid.dispute_claimed',
        ]);

        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_REFUND_BUYER,
            'note' => 'Lot was clearly misdescribed, buyer made whole.',
        ])->assertOk()
            ->assertJsonPath('data.status', PointBidDispute::STATUS_RESOLVED)
            ->assertJsonPath('data.resolution', PointBidDispute::RESOLUTION_REFUND_BUYER)
            ->assertJsonPath('data.refund_amount', 500000)
            ->assertJsonPath('data.seller_amount', 475000)
            ->assertJsonPath('data.resolver.id', $admin->id)
            ->assertJsonPath('data.resolution_note', 'Lot was clearly misdescribed, buyer made whole.');

        $this->assertSame(1000000, $this->balance($buyer));
        $this->assertSame(0, $this->balance($seller));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_POINTBID_CLEARING));

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $buyer->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'reason' => WalletTransaction::REASON_POINTBID_REFUND,
            'amount' => 500000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $seller->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'reason' => WalletTransaction::REASON_POINTBID_SALE_REVERSAL,
            'amount' => 475000,
        ]);

        $this->getJson('/api/v1/admin/pointbid/disputes?open_only=true')
            ->assertOk()
            ->assertJsonPath('meta.open', 0)
            ->assertJsonPath('data', []);

        $this->getJson('/api/v1/admin/pointbid/disputes?resolution='.PointBidDispute::RESOLUTION_REFUND_BUYER)
            ->assertOk()
            ->assertJsonPath('data.0.id', $disputeId)
            ->assertJsonPath('data.0.respondent.id', $seller->id);

        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_RELEASE_SELLER,
        ])->assertUnprocessable();

        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/pointbid/disputes')
            ->assertOk()
            ->assertJsonPath('meta.open', 0)
            ->assertJsonPath('data.0.id', $disputeId);

        $this->getJson("/api/v1/pointbid/trust/{$seller->id}")
            ->assertOk()
            ->assertJsonPath('data.lost_disputes', 1)
            ->assertJsonPath('data.score', 46);

        $this->getJson("/api/v1/pointbid/trust/{$buyer->id}")
            ->assertOk()
            ->assertJsonPath('data.lost_disputes', 0)
            ->assertJsonPath('data.score', 51);
    }

    public function test_a_split_refund_shares_the_loss_and_a_release_to_the_seller_moves_nothing(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $admin = User::factory()->admin()->create();

        $disputeId = $this->openDispute($buyer, $deal['transaction']);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_SPLIT,
        ])->assertUnprocessable()->assertJsonPath('error.details.refund_amount.0', 'The refund amount field is required when resolution is split.');

        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_SPLIT,
            'refund_amount' => 500000,
        ])->assertUnprocessable();

        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_SPLIT,
            'refund_amount' => 200000,
            'note' => 'Half back for the scratched barrel.',
        ])->assertOk()->assertJsonPath('data.refund_amount', 200000);

        $this->assertSame(700000, $this->balance($buyer));
        $this->assertSame(275000, $this->balance($seller));
        $this->assertSame(25000, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));
        $this->assertSame(0, $this->systemBalance(WalletService::ACCOUNT_POINTBID_CLEARING));

        $other = $this->settledDeal();
        $otherDispute = $this->openDispute($other['seller'], $other['transaction']);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$otherDispute}/dismiss", [
            'note' => 'Buyer never collected, seller kept the lot.',
        ])->assertOk()
            ->assertJsonPath('data.status', PointBidDispute::STATUS_DISMISSED)
            ->assertJsonPath('data.resolution', PointBidDispute::RESOLUTION_NO_FAULT);

        $this->assertSame(500000, $this->balance($other['buyer']));
        $this->assertSame(475000, $this->balance($other['seller']));

        Sanctum::actingAs($other['buyer']);
        $this->postJson("/api/v1/pointbid/disputes/{$otherDispute}/messages", [
            'body' => 'Arguing after the file was already closed.',
        ])->assertUnprocessable()->assertJsonPath('error.details.body.0', 'This dispute is closed.');
    }

    public function test_releasing_the_deal_to_the_seller_leaves_every_account_untouched(): void
    {
        $deal = $this->settledDeal();
        $admin = User::factory()->admin()->create();

        $disputeId = $this->openDispute($deal['buyer'], $deal['transaction']);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/pointbid/disputes/{$disputeId}/resolve", [
            'resolution' => PointBidDispute::RESOLUTION_RELEASE_SELLER,
        ])->assertOk()
            ->assertJsonPath('data.refund_amount', null)
            ->assertJsonPath('data.seller_amount', null);

        $this->assertSame(500000, $this->balance($deal['buyer']));
        $this->assertSame(475000, $this->balance($deal['seller']));
        $this->assertSame(25000, $this->systemBalance(WalletService::ACCOUNT_PLATFORM_REVENUE));

        $this->getJson('/api/v1/admin/pointbid/disputes?status='.PointBidDispute::STATUS_RESOLVED)
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        Sanctum::actingAs($deal['buyer']);
        $this->getJson("/api/v1/pointbid/trust/{$deal['buyer']->id}")
            ->assertOk()
            ->assertJsonPath('data.lost_disputes', 1);
    }

    public function test_a_moderator_hides_a_review_and_publishes_it_again(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $admin = User::factory()->admin()->create();

        Sanctum::actingAs($buyer);
        $reviewId = (int) $this->postJson("/api/v1/pointbid/transactions/{$deal['transaction']->id}/reviews", [
            'rating' => 1,
            'comment' => 'Never shipped the lens and stopped replying to messages.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($seller);
        $this->patchJson("/api/v1/admin/pointbid/reviews/{$reviewId}/visibility", [
            'visibility' => 'hidden',
        ])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/pointbid/reviews/{$reviewId}/visibility", [
            'visibility' => 'unlisted',
        ])->assertUnprocessable();

        $this->patchJson("/api/v1/admin/pointbid/reviews/{$reviewId}/visibility", [
            'visibility' => 'hidden',
        ])->assertOk()->assertJsonPath('data.visibility', 'hidden');

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/pointbid/reviews?mine=received')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson("/api/v1/pointbid/trust/{$seller->id}")
            ->assertOk()
            ->assertJsonPath('data.rating_count', 0)
            ->assertJsonPath('data.score', 51);

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/pointbid/reviews/{$reviewId}/visibility", [
            'visibility' => 'published',
        ])->assertOk()->assertJsonPath('data.visibility', 'published');

        $this->getJson("/api/v1/pointbid/trust/{$seller->id}")
            ->assertOk()
            ->assertJsonPath('data.negative_count', 1)
            ->assertJsonPath('data.score', 41);

        $this->getJson('/api/v1/admin/pointbid/reviews?visibility=hidden')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_the_admin_queue_reports_the_open_work_and_audit_trail(): void
    {
        $deal = $this->settledDeal();
        $admin = User::factory()->admin()->create();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/pointbid/disputes')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.open', 0)
            ->assertJsonPath('data', []);

        $disputeId = $this->openDispute($deal['buyer'], $deal['transaction']);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/pointbid/disputes?open_only=true')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.open', 1)
            ->assertJsonPath('data.0.id', $disputeId);

        $this->getJson("/api/v1/admin/pointbid/disputes?user_id={$deal['seller']->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/admin/pointbid/disputes?user_id=999999')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/pointbid/disputes')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/admin/pointbid/audit?action=pointbid.dispute_opened')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'pointbid.dispute_opened');
    }
}
