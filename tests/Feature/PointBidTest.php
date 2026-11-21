<?php

namespace Tests\Feature;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PointBidTest extends TestCase
{
    use RefreshDatabase;

    private function listing(array $attributes = []): MarketplaceListing
    {
        $seller = $attributes['seller'] ?? User::factory()->create();
        unset($attributes['seller']);

        return MarketplaceListing::query()->create(array_merge([
            'user_id' => $seller->id,
            'title' => 'Sealed camera '.Str::random(6),
            'slug' => 'sealed-camera-'.Str::lower(Str::random(10)),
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

    private function balance(User $user): int
    {
        return (int) LoyaltyAccount::query()->where('user_id', $user->id)->value('points_balance');
    }

    private function fundWallet(User $user, int $amount): void
    {
        app(WalletService::class)->credit($user, $amount, WalletTransaction::REASON_TOPUP);
    }

    private function walletBalance(User $user): int
    {
        return (int) app(WalletService::class)->wallet($user->refresh())->balance;
    }

    private function offer(MarketplaceListing $listing, User $buyer, int $amount): int
    {
        Sanctum::actingAs($buyer);

        return (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/offers", [
            'amount' => $amount,
            'message' => 'Serious buyer.',
        ])->assertCreated()->json('data.id');
    }

    private function selectOffer(MarketplaceListing $listing, User $seller, int $offerId): PointBidPrivateTransaction
    {
        Sanctum::actingAs($seller);

        $id = (int) $this->postJson("/api/v1/pointbid/listings/{$listing->id}/select-offer", [
            'offer_id' => $offerId,
        ])->assertCreated()->json('data.id');

        return PointBidPrivateTransaction::query()->findOrFail($id);
    }

    public function test_private_mode_keeps_sealed_offers_and_final_price_hidden_until_dual_confirmation(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $rival = User::factory()->create();
        $predictor = User::factory()->create();
        $outsider = User::factory()->create();

        $listing = $this->listing(['seller' => $seller]);

        $buyerOfferId = $this->offer($listing, $buyer, 500000);
        $rivalOfferId = $this->offer($listing, $rival, 450000);

        Sanctum::actingAs($seller);
        $this->getJson("/api/v1/pointbid/listings/{$listing->id}/offers")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        Sanctum::actingAs($rival);
        $this->getJson("/api/v1/pointbid/listings/{$listing->id}/offers")->assertForbidden();
        $this->patchJson("/api/v1/pointbid/offers/{$buyerOfferId}", ['status' => 'withdrawn'])
            ->assertForbidden();

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/marketplace/{$listing->id}")
            ->assertOk()
            ->assertJsonPath('data.my_private_offer', null)
            ->assertJsonMissing(['amount' => 500000])
            ->assertJsonMissing(['amount' => 450000]);

        Sanctum::actingAs($seller);
        $prediction = $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'range',
            'question' => 'Where will the final price land?',
            'options' => [
                ['min' => 0, 'max' => 300000, 'label' => 'Low'],
                ['min' => 300001, 'max' => 600000, 'label' => 'Mid'],
                ['min' => 600001, 'max' => 2000000, 'label' => 'High'],
            ],
        ])->assertCreated()->json('data');

        $middle = collect($prediction['options'])->firstWhere('label', 'Mid');

        $this->fund($predictor, 1000);
        $this->fund($buyer, 1000);
        $this->fundWallet($buyer, 500000);

        Sanctum::actingAs($predictor);
        $this->postJson("/api/v1/pointbid/predictions/{$prediction['id']}/stake", [
            'option_id' => $middle['id'],
            'points' => 100,
        ])->assertCreated();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/predictions/{$prediction['id']}/stake", [
            'option_id' => $middle['id'],
            'points' => 100,
        ])->assertCreated();

        $transaction = $this->selectOffer($listing, $seller, $buyerOfferId);

        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.final_price', 500000)
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_AWAITING);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}")->assertForbidden();
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/ledger")->assertForbidden();

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.buyer_confirmed', true)
            ->assertJsonPath('data.seller_confirmed', false)
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_AWAITING);

        // A repeated confirmation is a no-op, not a second finalisation.
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_AWAITING);

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_CONFIRMED)
            ->assertJsonPath('data.final_price', 500000);

        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/ledger")
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'recorded')
            ->assertJsonPath('data.0.price', 500000);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/pointbid/predictions/{$prediction['id']}")
            ->assertOk()
            ->assertJsonPath('data.status', PointBidPrediction::STATUS_SETTLED)
            ->assertJsonPath('data.winning_option_id', $middle['id'])
            ->assertJsonMissingPath('data.hidden_price')
            ->assertJsonMissingPath('data.settlement_price');

        // Predictor: 1000 - 100 + 126. Buyer (participant, 50% weight): 1000 - 100 + 63.
        $this->assertSame(1026, $this->balance($predictor));
        $this->assertSame(963, $this->balance($buyer));

        $this->getJson("/api/v1/marketplace/{$listing->id}")
            ->assertOk()
            ->assertJsonPath('data.status', MarketplaceListing::STATUS_SOLD)
            ->assertJsonPath('data.is_sold_via_private', true)
            ->assertJsonPath('data.price', null);

        $this->assertSame(500000, $transaction->refresh()->final_price);
        $this->assertSame(25000, $transaction->commission_amount);
        $this->assertNotNull(PointBidPrediction::query()->find($prediction['id'])?->settled_at);

        // Wallet settlement: buyer debit, seller payout and commission clearing.
        $wallets = app(WalletService::class);
        $this->assertSame(0, $this->walletBalance($buyer));
        $this->assertSame(475000, $this->walletBalance($seller));
        $this->assertSame(0, (int) $wallets->system(WalletService::ACCOUNT_POINTBID_CLEARING)->refresh()->balance);
        $this->assertSame(25000, (int) $wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE)->refresh()->balance);

        $payment = Payment::query()
            ->where('subject_type', $transaction->getMorphClass())
            ->where('subject_id', $transaction->id)
            ->sole();

        $this->assertSame(Payment::STATUS_SUCCEEDED, $payment->status);
        $this->assertSame(500000, (int) $payment->amount);

        $this->assertDatabaseHas('payment_settlements', [
            'payment_id' => $payment->id,
            'module' => 'pointbid',
            'event' => 'pointbid.transaction_settled',
            'status' => PaymentSettlement::STATUS_SETTLED,
            'amount' => 500000,
            'commission_amount' => 25000,
        ]);

        Sanctum::actingAs($buyer);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/settlement")
            ->assertOk()
            ->assertJsonPath('data.settled', true)
            ->assertJsonPath('data.settlement.module', 'pointbid')
            ->assertJsonPath('data.settlement.amount', 500000);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/pointbid/transactions/{$transaction->id}/settlement")->assertForbidden();

        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/pointbid')
            ->assertOk()
            ->assertJsonPath('data.transactions.confirmed_volume', 500000)
            ->assertJsonPath('data.transactions.commission_total', 25000);

        $this->getJson("/api/v1/admin/pointbid/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.final_price', 500000)
            ->assertJsonPath('data.commission_amount', 25000)
            ->assertJsonCount(1, 'data.ledger');

        $this->getJson('/api/v1/admin/pointbid/audit')
            ->assertOk()
            ->assertJsonFragment(['action' => 'pointbid.transaction_finalized'])
            ->assertJsonFragment(['action' => 'pointbid.prediction_settled']);

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/admin/pointbid/transactions/{$transaction->id}")->assertForbidden();
    }

    public function test_private_mode_only_accepts_range_binary_and_sold_not_sold_predictions(): void
    {
        $seller = User::factory()->create();
        $outsider = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);
        $publicListing = $this->listing([
            'seller' => $seller,
            'sale_mode' => MarketplaceListing::MODE_PUBLIC,
        ]);

        Sanctum::actingAs($seller);

        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'exact',
            'question' => 'Exact price?',
        ])->assertUnprocessable();

        $this->postJson("/api/v1/pointbid/listings/{$publicListing->id}/predictions", [
            'type' => 'range',
            'options' => [
                ['min' => 0, 'max' => 100],
                ['min' => 101, 'max' => 200],
            ],
        ])->assertUnprocessable();

        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'binary',
            'threshold' => 500000,
        ])->assertForbidden();

        Sanctum::actingAs($seller);

        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'binary',
            'threshold' => 500000,
        ])->assertCreated()
            ->assertJsonCount(2, 'data.options')
            ->assertJsonPath('data.threshold', 500000);

        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'sold_not_sold',
        ])->assertCreated();

        // One unsettled market per type keeps settlement unambiguous.
        $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'sold_not_sold',
        ])->assertUnprocessable();
    }

    public function test_cancelling_a_private_transaction_refunds_stakes_and_reopens_the_listing(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $predictor = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $offerId = $this->offer($listing, $buyer, 700000);

        Sanctum::actingAs($seller);
        $prediction = $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'sold_not_sold',
        ])->assertCreated()->json('data');

        $soldOption = collect($prediction['options'])->firstWhere('outcome', 'sold');

        $this->fund($predictor, 1000);
        Sanctum::actingAs($predictor);
        $this->postJson("/api/v1/pointbid/predictions/{$prediction['id']}/stake", [
            'option_id' => $soldOption['id'],
            'points' => 250,
        ])->assertCreated();
        $this->assertSame(750, $this->balance($predictor));

        $transaction = $this->selectOffer($listing, $seller, $offerId);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/cancel", [
            'reason' => 'buyer_changed_mind',
        ])->assertOk()->assertJsonPath('data.status', PointBidPrivateTransaction::STATUS_CANCELLED);

        $this->assertSame(1000, $this->balance($predictor));
        $this->assertSame(
            PointBidPrediction::STATUS_VOIDED,
            PointBidPrediction::query()->find($prediction['id'])?->status,
        );
        $this->assertSame(
            MarketplaceListing::STATUS_ACTIVE,
            $listing->refresh()->status,
        );

        $this->postJson("/api/v1/pointbid/transactions/{$transaction->id}/confirm")
            ->assertUnprocessable();
    }

    public function test_unconfirmed_transactions_expire_and_refund_stakes(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $predictor = User::factory()->create();
        $listing = $this->listing(['seller' => $seller]);

        $offerId = $this->offer($listing, $buyer, 900000);

        Sanctum::actingAs($seller);
        $prediction = $this->postJson("/api/v1/pointbid/listings/{$listing->id}/predictions", [
            'type' => 'binary',
            'threshold' => 800000,
        ])->assertCreated()->json('data');

        $yesOption = collect($prediction['options'])->firstWhere('outcome', 'yes');

        $this->fund($predictor, 500);
        Sanctum::actingAs($predictor);
        $this->postJson("/api/v1/pointbid/predictions/{$prediction['id']}/stake", [
            'option_id' => $yesOption['id'],
            'points' => 400,
        ])->assertCreated();

        $transaction = $this->selectOffer($listing, $seller, $offerId);

        $transaction->forceFill(['confirmation_deadline' => now()->subMinute()])->save();

        $this->artisan('pointbid:expire')->assertExitCode(0);

        $this->assertSame(
            PointBidPrivateTransaction::STATUS_EXPIRED,
            $transaction->refresh()->status,
        );
        $this->assertSame(500, $this->balance($predictor));
        $this->assertSame(
            PointBidPrediction::STATUS_VOIDED,
            PointBidPrediction::query()->find($prediction['id'])?->status,
        );
        $this->assertSame(MarketplaceListing::STATUS_ACTIVE, $listing->refresh()->status);
    }

    public function test_new_listings_default_to_public_mode_and_reject_sealed_offers(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();

        Sanctum::actingAs($seller);

        $id = (int) $this->postJson('/api/v1/marketplace', [
            'title' => 'Default mode kettle',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'category' => MarketplaceListing::CATEGORY_HOME,
            'price_type' => MarketplaceListing::PRICE_FIXED,
            'price' => 25000,
        ])->assertCreated()->json('data.id');

        $listing = MarketplaceListing::query()->findOrFail($id);
        $this->assertSame(MarketplaceListing::MODE_PUBLIC, $listing->sale_mode);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/v1/pointbid/listings/{$id}/offers", ['amount' => 24000])
            ->assertUnprocessable();
    }
}
