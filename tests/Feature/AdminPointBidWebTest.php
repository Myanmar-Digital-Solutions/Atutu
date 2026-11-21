<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidGamificationStat;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPointBidWebTest extends TestCase
{
    use RefreshDatabase;

    private function listing(User $seller, string $mode = MarketplaceListing::MODE_PRIVATE): MarketplaceListing
    {
        return MarketplaceListing::query()->create([
            'user_id' => $seller->id,
            'title' => 'Console camera '.Str::random(6),
            'slug' => 'console-camera-'.Str::lower(Str::random(10)),
            'description' => 'Private sale listing.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'sale_mode' => $mode,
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
    }

    private function auction(MarketplaceListing $listing, User $seller, array $overrides = []): PointBidAuction
    {
        return PointBidAuction::query()->create(array_merge([
            'marketplace_listing_id' => $listing->id,
            'seller_id' => $seller->id,
            'status' => PointBidAuction::STATUS_OPEN,
            'currency' => 'ATT',
            'starting_bid' => 100000,
            'min_increment' => 10000,
            'ends_at' => now()->addHours(2),
            'bids_count' => 0,
            'extension_count' => 0,
        ], $overrides));
    }

    public function test_admin_can_browse_the_pointbid_console(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $listing = $this->listing($seller);
        $auction = $this->auction($listing, $seller, [
            'current_bid' => 120000,
            'bids_count' => 1,
        ]);

        $bid = PointBidAuctionBid::query()->create([
            'pointbid_auction_id' => $auction->id,
            'user_id' => $buyer->id,
            'amount' => 120000,
            'status' => PointBidAuctionBid::STATUS_ACTIVE,
            'placed_at' => now(),
        ]);

        $auction->forceFill(['current_bid_id' => $bid->id])->save();

        $deal = PointBidPrivateTransaction::query()->create([
            'marketplace_listing_id' => $listing->id,
            'pointbid_auction_id' => $auction->id,
            'seller_id' => $seller->id,
            'buyer_id' => $buyer->id,
            'status' => PointBidPrivateTransaction::STATUS_AWAITING,
            'final_price' => 120000,
            'currency' => 'ATT',
            'commission_bps' => 500,
            'confirmation_deadline' => now()->addDay(),
        ]);

        PointBidGamificationStat::query()->create([
            'user_id' => $buyer->id,
            'score' => 100,
            'wins' => 1,
            'losses' => 0,
            'prediction_wins' => 0,
            'prediction_losses' => 0,
            'auction_wins' => 1,
            'auction_losses' => 0,
            'current_streak' => 1,
            'best_streak' => 1,
            'last_outcome' => 'win',
            'last_played_at' => now(),
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.pointbid.index'))
            ->assertOk()
            ->assertSee('PointBid')
            ->assertSee('Confirmed volume');

        $this->get(route('admin.pointbid.auctions'))
            ->assertOk()
            ->assertSee('Console camera')
            ->assertSee('#'.$auction->id);

        $this->get(route('admin.pointbid.auctions.show', $auction))
            ->assertOk()
            ->assertSee('Reserve')
            ->assertSee('120,000')
            ->assertSee($buyer->displayName());

        $this->get(route('admin.pointbid.deals'))
            ->assertOk()
            ->assertSee('Private deals')
            ->assertSee($buyer->displayName());

        $this->get(route('admin.pointbid.deals.show', $deal))
            ->assertOk()
            ->assertSee('Hidden-price ledger')
            ->assertSee('120,000');

        $this->get(route('admin.pointbid.leaderboard'))
            ->assertOk()
            ->assertSee($buyer->displayName())
            ->assertSee('Total points');
    }

    public function test_admin_can_cancel_an_open_auction_from_the_console(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $bidder = User::factory()->create();
        $listing = $this->listing($seller);
        $auction = $this->auction($listing, $seller, ['bids_count' => 1]);

        $bid = PointBidAuctionBid::query()->create([
            'pointbid_auction_id' => $auction->id,
            'user_id' => $bidder->id,
            'amount' => 100000,
            'status' => PointBidAuctionBid::STATUS_ACTIVE,
            'placed_at' => now(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.pointbid.auctions.cancel', $auction))
            ->assertRedirect();

        $this->assertSame(PointBidAuction::STATUS_CANCELLED, $auction->refresh()->status);
        $this->assertSame(PointBidAuctionBid::STATUS_VOIDED, $bid->refresh()->status);
    }

    public function test_non_admins_cannot_open_the_pointbid_console(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.pointbid.index'))
            ->assertForbidden();
    }

    public function test_private_listing_page_shows_the_pointbid_panel(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $listing = $this->listing($seller);
        $auction = $this->auction($listing, $seller, [
            'current_bid' => 110000,
            'bids_count' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.marketplace.listings.show', $listing))
            ->assertOk()
            ->assertSee('PointBid private mode')
            ->assertSee('#'.$auction->id);
    }
}
