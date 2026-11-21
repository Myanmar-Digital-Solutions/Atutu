<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Models\PointBidReview;
use App\Modules\PointBid\Models\PointBidTrustScore;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PointBidReviewTest extends TestCase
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
            'title' => 'Reviewed lens '.Str::random(6),
            'slug' => 'reviewed-lens-'.Str::lower(Str::random(10)),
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

    public function test_both_parties_review_a_settled_deal_and_trust_follows(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $transaction = $deal['transaction'];
        $stranger = User::factory()->create();

        Sanctum::actingAs($stranger);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 5,
            'comment' => 'This person is not in the deal at all.',
        ])->assertForbidden();

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 5,
            'comment' => 'fast',
        ])->assertUnprocessable()->assertJsonPath('error.details.comment.0', 'The comment field must be at least 10 characters.');

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 6,
            'comment' => 'Outside the scale entirely for this deal.',
        ])->assertUnprocessable()->assertJsonPath('error.details.rating.0', 'The rating field must not be greater than 5.');

        $reviewId = (int) $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 5,
            'comment' => 'Paid instantly and collected the lot on time.',
        ])->assertCreated()
            ->assertJsonPath('data.reviewer_role', 'seller')
            ->assertJsonPath('data.reviewee.id', $buyer->id)
            ->assertJsonPath('data.is_mine', true)
            ->json('data.id');

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 4,
            'comment' => 'Trying to review the very same deal twice.',
        ])->assertUnprocessable();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 4,
            'comment' => 'Item matched the listing photos exactly.',
        ])->assertCreated()
            ->assertJsonPath('data.reviewer_role', 'buyer')
            ->assertJsonPath('data.reviewee.id', $seller->id);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $buyer->id,
            'type' => 'pointbid.review_received',
        ]);

        $buyerTrust = $this->getJson("/api/v1/pointbid/trust/{$buyer->id}")->assertOk()
            ->assertJsonPath('data.rating_count', 1)
            ->assertJsonPath('data.deals', 1)
            ->json('data');

        $this->assertSame(5.0, (float) $buyerTrust['average_rating']);

        // 50 neutral + ten points for a five-star average + one per completed deal.
        $this->assertSame(61, $buyerTrust['score']);

        $this->assertSame(56, $this->getJson("/api/v1/pointbid/trust/{$seller->id}")->assertOk()->json('data.score'));

        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.can_review', false);

        $this->getJson("/api/v1/pointbid/reviews?user_id={$buyer->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reviewId);

        $this->getJson('/api/v1/pointbid/reviews?mine=written')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/pointbid/reviews?mine=received')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/pointbid/reviews?listing_id={$transaction->marketplace_listing_id}&rating=5")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews")->assertForbidden();
    }

    public function test_a_reviewer_can_edit_and_withdraw_their_own_review(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $buyer = $deal['buyer'];
        $transaction = $deal['transaction'];
        $stranger = User::factory()->create();

        Sanctum::actingAs($buyer);
        $reviewId = (int) $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 2,
            'comment' => 'The shutter sticks; not what the photos promised.',
        ])->assertCreated()->json('data.id');

        $this->assertLessThan(50, (int) PointBidTrustScore::query()
            ->where('user_id', $seller->id)
            ->value('score'));

        Sanctum::actingAs($stranger);
        $this->patchJson("/api/v1/pointbid/reviews/{$reviewId}", [
            'rating' => 5,
            'comment' => 'Not my review to change at all.',
        ])->assertForbidden();

        Sanctum::actingAs($seller);
        $this->patchJson("/api/v1/pointbid/reviews/{$reviewId}", [
            'rating' => 5,
            'comment' => 'The seller cannot rewrite the buyer review.',
        ])->assertForbidden();

        Sanctum::actingAs($buyer);
        $this->patchJson("/api/v1/pointbid/reviews/{$reviewId}", [
            'rating' => 5,
            'comment' => 'Seller replaced the shutter the next day.',
        ])->assertOk()
            ->assertJsonPath('data.rating', 5);

        $this->assertGreaterThan(50, (int) PointBidTrustScore::query()
            ->where('user_id', $seller->id)
            ->value('score'));

        $this->deleteJson("/api/v1/pointbid/reviews/{$reviewId}")->assertOk();

        $this->assertDatabaseMissing('pointbid_reviews', ['id' => $reviewId]);
        $this->assertSame(0, (int) PointBidReview::query()->where('reviewee_id', $seller->id)->count());

        $score = PointBidTrustScore::query()->where('user_id', $seller->id)->sole();
        $this->assertSame(0, (int) $score->rating_count);
        $this->assertSame(51, (int) $score->score);
    }

    public function test_reviews_expire_with_the_window_and_unsettled_deals_stay_closed(): void
    {
        $deal = $this->settledDeal();
        $seller = $deal['seller'];
        $transaction = $deal['transaction'];

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/reviews", [
            'rating' => 5,
            'comment' => 'Reviewing before the window even matters should pass.',
        ])->assertCreated();

        $window = (int) config('atutu.pointbid.review_window_days', 30);
        $transaction->forceFill(['confirmed_at' => now()->subDays($window + 1)])->save();

        $expired = $this->settledDeal();
        $expired['transaction']->forceFill(['confirmed_at' => now()->subDays($window + 2)])->save();

        Sanctum::actingAs($expired['seller']);
        $this->postJson("/api/v1/pointbid/transactions/{$expired['transaction']->id}/reviews", [
            'rating' => 4,
            'comment' => 'Too late now, the review window has shut.',
        ])->assertUnprocessable()->assertJsonPath('error.details.transaction.0', 'The review window for this deal closed '.(int) config('atutu.pointbid.review_window_days', 30).' days after it settled.');

        $other = $this->settledDeal();
        $other['transaction']->forceFill(['status' => PointBidPrivateTransaction::STATUS_AWAITING])->save();

        Sanctum::actingAs($other['buyer']);
        $this->postJson("/api/v1/pointbid/transactions/{$other['transaction']->id}/reviews", [
            'rating' => 4,
            'comment' => 'This deal has not settled yet, so no review.',
        ])->assertUnprocessable();
    }
}
