<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidGamificationEvent;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\AuctionService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PointBidAuctionTest extends TestCase
{
    use RefreshDatabase;

    private function listing(array $attributes = []): MarketplaceListing
    {
        $seller = $attributes['seller'] ?? User::factory()->create();
        unset($attributes['seller']);

        return MarketplaceListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'Auctioned camera '.Str::random(6),
            'slug' => 'auctioned-camera-'.Str::lower(Str::random(10)),
            'description' => 'Price-sensitive item sold in private mode.',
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
        ], $attributes));
    }

    private function fund(User $user, int $points): void
    {
        LoyaltyAccount::query()->create([
            'user_id' => $user->id,
            'points_balance' => $points,
            'lifetime_points' => $points,
            'lifetime_spend' => 0,
        ]);
    }

    private function fundWallet(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function createAuction(MarketplaceListing $listing, User $seller, array $overrides = []): PointBidAuction
    {
        Sanctum::actingAs($seller);

        $id = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/auctions", array_merge([
            'starting_bid' => 100000,
            'min_increment' => 10000,
            'ends_at' => now()->addHours(2)->toIso8601String(),
        ], $overrides))->assertCreated()->json('data.id');

        return PointBidAuction::query()->findOrFail($id);
    }

    private function bid(PointBidAuction $auction, User $user, int $amount): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/bids", ['amount' => $amount]);
    }

    public function test_ascending_bids_respect_the_starting_price_and_increment(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $rival = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $publicListing = $this->listing([
            'seller' => $seller,
            'sale_mode' => MarketplaceListing::MODE_PUBLIC,
        ]);

        $lockedPublic = $this->listing([
            'seller' => $seller,
            'sale_mode' => MarketplaceListing::MODE_PUBLIC,
        ]);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/auctions", [
            'starting_bid' => 100000,
            'ends_at' => now()->addHours(2)->toIso8601String(),
        ])->assertForbidden();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/listings/{$publicListing->id}/auctions", [
            'starting_bid' => 100000,
            'ends_at' => now()->addHours(2)->toIso8601String(),
        ])->assertCreated();

        config(['atutu.pointbid.auctions_allow_public_listings' => false]);

        $this->postJson("/api/v1/pointbid/listings/{$lockedPublic->id}/auctions", [
            'starting_bid' => 300000,
            'ends_at' => now()->addHours(2)->toIso8601String(),
        ])->assertUnprocessable();

        config(['atutu.pointbid.auctions_allow_public_listings' => true]);

        $auction = $this->createAuction($listing, $seller, ['reserve_price' => 150000]);

        $this->assertNull($auction->current_bid);
        $this->assertSame(150000, $auction->reserve_price);
        $this->assertTrue($auction->hasReserve());

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/auctions", [
            'starting_bid' => 200000,
            'ends_at' => now()->addHours(2)->toIso8601String(),
        ])->assertUnprocessable();

        $this->bid($auction, $seller, 100000)->assertUnprocessable();
        $this->bid($auction, $buyer, 90000)->assertUnprocessable();

        $this->bid($auction, $buyer, 100000)->assertCreated();
        $this->bid($auction, $buyer, 110000)->assertUnprocessable();

        $this->bid($auction, $rival, 105000)->assertUnprocessable();
        $this->bid($auction, $rival, 110000)->assertCreated();

        $auction->refresh();
        $this->assertSame(110000, $auction->current_bid);
        $this->assertSame(2, $auction->bids_count);
        $this->assertFalse($auction->reserveMet());

        $this->assertSame(
            PointBidAuctionBid::STATUS_OUTBID,
            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $auction->id)
                ->where('user_id', $buyer->id)
                ->value('status'),
        );

        $this->getJson("/api/v1/pointbid/auctions/{$auction->id}/bids")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.amount', 110000);

        Sanctum::actingAs($rival);
        $this->getJson("/api/v1/marketplace/{$listing->id}")
            ->assertOk()
            ->assertJsonPath('data.pointbid_auction.current_bid', 110000)
            ->assertJsonPath('data.pointbid_auction.my_bid.amount', 110000)
            ->assertJsonPath('data.pointbid_auction.has_reserve', true)
            ->assertJsonPath('data.pointbid_auction.reserve_met', false)
            ->assertJsonMissingPath('data.pointbid_auction.reserve_price');

        $this->getJson("/api/v1/pointbid/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonPath('data.leading_bidder.id', $rival->id)
            ->assertJsonPath('data.can_bid', false);
    }

    public function test_late_bids_extend_the_auction_within_the_anti_snipe_window(): void
    {
        config([
            'atutu.pointbid.auction_min_duration_minutes' => 1,
            'atutu.pointbid.auction_anti_snipe_seconds' => 120,
        ]);

        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller, [
            'ends_at' => now()->addSeconds(90)->toIso8601String(),
        ]);

        $originalEnd = $auction->ends_at->copy();

        $this->bid($auction, $buyer, 100000)->assertCreated();

        $auction->refresh();
        $this->assertTrue($auction->ends_at->greaterThan($originalEnd));
        $this->assertSame(1, $auction->extension_count);
    }

    public function test_due_auction_closes_into_a_dual_confirmation_sale_and_scores_winner_and_losers(): void
    {
        $seller = User::factory()->create();
        $winner = User::factory()->create();
        $loser = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller);

        $this->bid($auction, $loser, 110000)->assertCreated();
        $this->bid($auction, $winner, 120000)->assertCreated();

        $this->travel(3)->hours();
        $this->artisan('pointbid:expire')->assertExitCode(0);

        $auction->refresh();
        $this->assertSame(PointBidAuction::STATUS_CLOSED, $auction->status);
        $this->assertSame(PointBidAuction::CLOSE_SOLD, $auction->close_reason);
        $this->assertSame($winner->id, $auction->winner_id);
        $this->assertNotNull($auction->winning_bid_id);

        $this->assertSame(
            PointBidAuctionBid::STATUS_WON,
            PointBidAuctionBid::query()->find($auction->winning_bid_id)?->status,
        );
        $this->assertSame(
            PointBidAuctionBid::STATUS_LOST,
            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $auction->id)
                ->where('user_id', $loser->id)
                ->value('status'),
        );

        $transaction = PointBidPrivateTransaction::query()
            ->where('pointbid_auction_id', $auction->id)
            ->firstOrFail();

        $this->assertSame(120000, $transaction->final_price);
        $this->assertSame($winner->id, $transaction->buyer_id);
        $this->assertSame(MarketplaceListing::STATUS_RESERVED, $listing->refresh()->status);

        Sanctum::actingAs($winner);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.pointbid_auction_id', $auction->id)
            ->assertJsonPath('data.final_price', 120000);

        $this->getJson('/api/v1/pointbid/gamification')
            ->assertOk()
            ->assertJsonPath('data.stats.score', 100)
            ->assertJsonPath('data.stats.wins', 1)
            ->assertJsonPath('data.stats.auction_wins', 1)
            ->assertJsonPath('data.stats.current_streak', 1)
            ->assertJsonPath('data.rank', 1);

        Sanctum::actingAs($loser);
        $this->getJson('/api/v1/pointbid/gamification')
            ->assertOk()
            ->assertJsonPath('data.stats.score', 5)
            ->assertJsonPath('data.stats.losses', 1)
            ->assertJsonPath('data.stats.auction_losses', 1)
            ->assertJsonPath('data.stats.current_streak', 0);

        $this->getJson('/api/v1/pointbid/gamification/leaderboard')
            ->assertOk()
            ->assertJsonPath('meta.me.rank', 2)
            ->assertJsonPath('data.0.user.id', $winner->id)
            ->assertJsonPath('data.0.rank', 1);

        // Re-running the scheduler is a no-op for an auction that already closed.
        $this->artisan('pointbid:expire')->assertExitCode(0);
        $this->assertSame(
            2,
            PointBidGamificationEvent::query()->where('subject_id', $auction->id)->count(),
        );

        $this->fundWallet($winner, 120000);

        Sanctum::actingAs($winner);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")->assertOk();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_CONFIRMED);

        $this->assertSame(PointBidAuction::STATUS_SETTLED, $auction->refresh()->status);
        $this->assertSame(MarketplaceListing::STATUS_SOLD, $listing->refresh()->status);
    }

    public function test_auctions_close_without_a_sale_when_there_are_no_bids_or_the_reserve_is_unmet(): void
    {
        $seller = User::factory()->create();
        $bidder = User::factory()->create();
        $noBidsListing = $this->listing(['seller' => $seller]);
        $reservedListing = $this->listing(['seller' => $seller]);

        $noBids = $this->createAuction($noBidsListing, $seller, [
            'ends_at' => now()->addMinutes(12)->toIso8601String(),
        ]);

        $reserved = $this->createAuction($reservedListing, $seller, [
            'reserve_price' => 500000,
            'ends_at' => now()->addMinutes(12)->toIso8601String(),
        ]);

        $this->bid($reserved, $bidder, 100000)->assertCreated();

        $this->travel(13)->minutes();
        $this->artisan('pointbid:expire')->assertExitCode(0);

        $noBids->refresh();
        $this->assertSame(PointBidAuction::STATUS_VOIDED, $noBids->status);
        $this->assertSame(PointBidAuction::CLOSE_NO_BIDS, $noBids->close_reason);

        $reserved->refresh();
        $this->assertSame(PointBidAuction::STATUS_VOIDED, $reserved->status);
        $this->assertSame(PointBidAuction::CLOSE_RESERVE_NOT_MET, $reserved->close_reason);
        $this->assertSame(
            PointBidAuctionBid::STATUS_VOIDED,
            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $reserved->id)
                ->value('status'),
        );

        $this->assertSame(0, PointBidPrivateTransaction::query()->count());
        $this->assertSame(0, PointBidGamificationEvent::query()->count());
        $this->assertSame(MarketplaceListing::STATUS_ACTIVE, $noBidsListing->refresh()->status);
        $this->assertSame(MarketplaceListing::STATUS_ACTIVE, $reservedListing->refresh()->status);
    }

    public function test_sellers_cannot_cancel_auctions_with_bids_but_admins_can(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller);
        $this->bid($auction, $buyer, 100000)->assertCreated();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/cancel")->assertUnprocessable();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidAuction::STATUS_CANCELLED);

        $this->assertSame(
            PointBidAuctionBid::STATUS_VOIDED,
            PointBidAuctionBid::query()
                ->where('pointbid_auction_id', $auction->id)
                ->value('status'),
        );
        $this->assertSame(MarketplaceListing::STATUS_ACTIVE, $listing->refresh()->status);

        $fresh = $this->createAuction($listing, $seller);
        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/auctions/{$fresh->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidAuction::STATUS_CANCELLED);
    }

    public function test_sealed_offers_cannot_be_selected_while_an_auction_is_running(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller);

        Sanctum::actingAs($buyer);
        $offerId = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/offers", [
            'amount' => 500000,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/select-offer", [
            'offer_id' => $offerId,
        ])->assertUnprocessable();

        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/cancel")->assertOk();

        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/select-offer", [
            'offer_id' => $offerId,
        ])->assertCreated();
    }

    public function test_cancelling_the_winning_transaction_reopens_the_listing_and_cancels_the_auction(): void
    {
        $seller = User::factory()->create();
        $winner = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller);
        $this->bid($auction, $winner, 100000)->assertCreated();

        $this->travel(3)->hours();
        $this->artisan('pointbid:expire')->assertExitCode(0);

        $transaction = PointBidPrivateTransaction::query()
            ->where('pointbid_auction_id', $auction->id)
            ->firstOrFail();

        Sanctum::actingAs($winner);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/cancel", [
            'reason' => 'buyer_changed_mind',
        ])->assertOk();

        $this->assertSame(PointBidAuction::STATUS_CANCELLED, $auction->refresh()->status);
        $this->assertSame(
            PointBidAuction::CLOSE_TRANSACTION_CANCELLED,
            $auction->close_reason,
        );
        $this->assertSame(MarketplaceListing::STATUS_ACTIVE, $listing->refresh()->status);
    }

    public function test_prediction_wins_feed_the_same_gamification_score(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $predictor = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        Sanctum::actingAs($seller);
        $prediction = $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'sold_not_sold',
        ])->assertCreated()->json('data');

        $soldOption = collect($prediction['options'])->firstWhere('outcome', 'sold');

        $this->fund($predictor, 1000);
        Sanctum::actingAs($predictor);
        $this->postJson("/api/v1/pointbid/predictions/{$prediction['id']}/stake", [
            'option_id' => $soldOption['id'],
            'points' => 100,
        ])->assertCreated();

        Sanctum::actingAs($buyer);
        $offerId = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/offers", [
            'amount' => 500000,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($seller);
        $transactionId = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/select-offer", [
            'offer_id' => $offerId,
        ])->assertCreated()->json('data.id');

        $this->fundWallet($buyer, 500000);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/transactions/{$transactionId}/confirm")->assertOk();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/transactions/{$transactionId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_CONFIRMED);

        Sanctum::actingAs($predictor);
        $this->getJson('/api/v1/pointbid/gamification')
            ->assertOk()
            ->assertJsonPath('data.stats.score', 50)
            ->assertJsonPath('data.stats.wins', 1)
            ->assertJsonPath('data.stats.prediction_wins', 1)
            ->assertJsonPath('data.stats.auction_wins', 0);

        $this->assertSame(
            PointBidPrediction::STATUS_SETTLED,
            PointBidPrediction::query()->find($prediction['id'])?->status,
        );
    }

    public function test_admin_auction_and_gamification_views_stay_admin_only(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller, [
            'reserve_price' => 300000,
        ]);
        $this->bid($auction, $buyer, 100000)->assertCreated();

        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/admin/pointbid/auctions')->assertForbidden();
        $this->getJson("/api/v1/admin/pointbid/auctions/{$auction->id}")->assertForbidden();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/pointbid/auctions')
            ->assertOk()
            ->assertJsonPath('data.0.reserve_price', 300000)
            ->assertJsonPath('data.0.current_bid', 100000);

        $this->getJson("/api/v1/admin/pointbid/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonPath('data.reserve_price', 300000)
            ->assertJsonPath('data.bids.0.amount', 100000);

        $this->getJson('/api/v1/admin/pointbid')
            ->assertOk()
            ->assertJsonPath('data.auctions.total', 1)
            ->assertJsonPath('data.auctions.bids', 1);

        $this->getJson('/api/v1/admin/pointbid/gamification')->assertOk();
    }

    public function test_buy_now_settles_the_lot_instantly_and_blocks_ordinary_bids(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $watcher = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller, [
            'starting_bid' => 100000,
            'min_increment' => 10000,
            'buy_now_price' => 500000,
        ]);

        $this->assertSame(500000, $auction->buy_now_price);
        $this->assertTrue($auction->hasBuyNow());

        $this->bid($auction, $buyer, 500000)->assertUnprocessable();
        $this->bid($auction, $buyer, 490000)->assertCreated();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/buy-now")->assertUnprocessable();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/buy-now")->assertUnprocessable();

        $this->fundWallet($buyer, 1000000);

        Sanctum::actingAs($watcher);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/watch")->assertCreated();
        $this->getJson("/api/v1/pointbid/auctions/{$auction->id}")->assertOk()
            ->assertJsonPath('data.is_watching', true);

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/auctions/{$auction->id}")->assertOk()
            ->assertJsonPath('data.can_buy_now', true)
            ->assertJsonPath('data.buy_now_price', 500000);

        $transactionId = $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/buy-now")
            ->assertCreated()
            ->json('data.id');

        $auction->refresh();
        $this->assertSame(PointBidAuction::STATUS_SETTLED, $auction->status);
        $this->assertSame(PointBidAuction::CLOSE_BUY_NOW, $auction->close_reason);
        $this->assertSame((int) $buyer->id, (int) $auction->winner_id);

        $listing->refresh();
        $this->assertSame(MarketplaceListing::STATUS_SOLD, $listing->status);

        $transaction = PointBidPrivateTransaction::query()->findOrFail($transactionId);
        $this->assertSame(PointBidPrivateTransaction::STATUS_CONFIRMED, $transaction->status);
        $this->assertSame(500000, $transaction->final_price);

        // The instant price is a firm offer, so both confirmations are stamped
        // at once and the ledger sees one purchase, one payout and one fee.
        $this->assertSame(500000, app(WalletService::class)->summary($buyer)['balance']);
        $this->assertSame(475000, app(WalletService::class)->summary($seller)['balance']);

        $this->assertSame(
            ['pointbid_purchase'],
            WalletTransaction::query()
                ->where('user_id', $buyer->id)
                ->where('reason', WalletTransaction::REASON_POINTBID_PURCHASE)
                ->pluck('reason')
                ->all(),
        );

        $buyNowBid = PointBidAuctionBid::query()
            ->where('pointbid_auction_id', $auction->id)
            ->where('kind', PointBidAuctionBid::KIND_BUY_NOW)
            ->sole();

        $this->assertSame(PointBidAuctionBid::STATUS_WON, $buyNowBid->status);
        $this->assertSame(500000, (int) $buyNowBid->amount);
    }

    public function test_watch_alerts_fire_once_when_a_lot_is_closing(): void
    {
        $seller = User::factory()->create();
        $watcher = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $auction = $this->createAuction($listing, $seller);
        $auction->forceFill(['ends_at' => now()->addSeconds(20)])->save();

        Sanctum::actingAs($watcher);
        $this->postJson("/api/v1/pointbid/auctions/{$auction->id}/watch")->assertCreated();

        $this->assertSame(1, app(AuctionService::class)->notifyEndingSoon());
        $this->assertSame(0, app(AuctionService::class)->notifyEndingSoon());

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $watcher->id,
            'type' => 'pointbid.auction_ending_soon',
        ]);

        Sanctum::actingAs($watcher);
        $this->deleteJson("/api/v1/pointbid/auctions/{$auction->id}/watch")->assertOk();
        $this->getJson("/api/v1/pointbid/auctions/{$auction->id}")->assertOk()
            ->assertJsonPath('data.is_watching', false);
    }

    public function test_seller_console_aggregates_lots_bids_and_net_revenue(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $watcher = User::factory()->create();

        $watchedListing = $this->listing(['seller' => $seller]);
        $soldListing = $this->listing(['seller' => $seller, 'title' => 'Buy now lens '.Str::random(6)]);

        $watched = $this->createAuction($watchedListing, $seller);
        $this->bid($watched, $buyer, 100000)->assertCreated();
        $this->bid($watched, $watcher, 110000)->assertCreated();

        $instant = $this->createAuction($soldListing, $seller, ['buy_now_price' => 500000]);
        $this->fundWallet($buyer, 1000000);
        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/auctions/{$instant->id}/buy-now")->assertCreated();

        Sanctum::actingAs($watcher);
        $this->postJson("/api/v1/pointbid/auctions/{$watched->id}/watch")->assertCreated();
        $this->getJson('/api/v1/pointbid/auctions?mine=watching')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $watched->id)
            ->assertJsonPath('data.0.is_watching', true);

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/pointbid/auctions?mine=bogus')->assertUnprocessable();

        $summary = $this->getJson('/api/v1/pointbid/seller/summary')->assertOk()
            ->assertJsonPath('data.seller_id', $seller->id)
            ->assertJsonPath('data.auctions.total', 2)
            ->assertJsonPath('data.auctions.open', 1)
            ->assertJsonPath('data.auctions.sold', 1)
            ->assertJsonPath('data.auctions.buy_now_lots', 1)
            ->assertJsonPath('data.auctions.bids', 3)
            ->assertJsonPath('data.auctions.bidders', 2)
            ->assertJsonPath('data.auctions.watchers', 1)
            ->assertJsonPath('data.sales.confirmed', 1)
            ->assertJsonPath('data.sales.gross', 500000)
            ->assertJsonPath('data.sales.commission', 25000)
            ->assertJsonPath('data.sales.net', 475000)
            ->assertJsonPath('data.purchases.deals', 0)
            ->json('data');

        $this->assertSame(2, $summary['auctions']['total']);
        $this->assertGreaterThan(0.0, $summary['auctions']['sell_through_rate']);

        $this->getJson('/api/v1/pointbid/seller/analytics')->assertOk()
            ->assertJsonPath('data.currency', 'MMK')
            ->assertJsonPath('data.totals.auctions', 2)
            ->assertJsonPath('data.totals.bids', 3)
            ->assertJsonPath('data.totals.lots_sold', 1)
            ->assertJsonPath('data.totals.gross', 500000)
            ->assertJsonPath('data.totals.commission', 25000)
            ->assertJsonPath('data.close_reasons.0.close_reason', 'buy_now')
            ->assertJsonPath('data.top_listings.0.bids', 2)
            ->assertJsonStructure([
                'data' => [
                    'window' => ['from', 'to', 'days'],
                    'series' => [['date', 'auctions', 'bids', 'lots_sold', 'gross', 'commission', 'net']],
                    'top_listings' => [['marketplace_listing_id', 'title', 'lots', 'bids', 'highest_bid', 'watchers']],
                ],
            ]);
    }
}
