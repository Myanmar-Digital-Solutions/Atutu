<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_trade_listings(): void
    {
        $admin = User::factory()->admin()->create();
        $listing = $this->listing();

        TradeInquiry::query()->create([
            'trade_listing_id' => $listing->id,
            'user_id' => User::factory()->create()->id,
            'message' => 'Please confirm the delivery window.',
            'status' => TradeInquiry::STATUS_PENDING,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.trades.index'), false);

        $this->get(route('admin.trades.index'))->assertOk()->assertSee($listing->title);
        $this->get(route('admin.trades.show', $listing))
            ->assertOk()
            ->assertSee($listing->title)
            ->assertSee('Please confirm the delivery window.');

        $this->post(route('admin.trades.status', $listing), [
            'status' => TradeListing::STATUS_PAUSED,
        ])->assertRedirect();
        $this->assertDatabaseHas('trade_listings', [
            'id' => $listing->id,
            'status' => TradeListing::STATUS_PAUSED,
        ]);

        $this->post(route('admin.trades.feature', $listing))->assertRedirect();
        $this->assertDatabaseHas('trade_listings', [
            'id' => $listing->id,
            'is_featured' => true,
        ]);

        $this->delete(route('admin.trades.destroy', $listing))
            ->assertRedirect(route('admin.trades.index', ['intent' => TradeListing::INTENT_OFFER]));

        $this->assertDatabaseMissing('trade_listings', ['id' => $listing->id]);
        $this->assertDatabaseMissing('trade_inquiries', ['trade_listing_id' => $listing->id]);
    }

    public function test_admin_can_review_offers_and_wants_separately(): void
    {
        $admin = User::factory()->admin()->create();
        $offer = $this->listing();
        $want = $this->listing([
            'title' => 'Admin Trade Wanted Rice',
            'slug' => 'admin-trade-wanted-rice',
            'intent' => TradeListing::INTENT_WANT,
            'category' => TradeListing::CATEGORY_FOOD,
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.trades.index', ['intent' => TradeListing::INTENT_OFFER]))
            ->assertOk()
            ->assertSee('Trade offers')
            ->assertSee($offer->title)
            ->assertDontSee($want->title);

        $this->get(route('admin.trades.index', ['intent' => TradeListing::INTENT_WANT]))
            ->assertOk()
            ->assertSee('Trade wants')
            ->assertSee($want->title)
            ->assertDontSee($offer->title);

        $this->get(route('admin.trades.index'))
            ->assertOk()
            ->assertSee($offer->title)
            ->assertSee($want->title);
    }

    public function test_admin_trade_status_rejects_unknown_state(): void
    {
        $admin = User::factory()->admin()->create();
        $listing = $this->listing();

        $this->actingAs($admin)
            ->post(route('admin.trades.status', $listing), ['status' => 'bogus'])
            ->assertSessionHasErrors('status');

        $this->assertDatabaseHas('trade_listings', [
            'id' => $listing->id,
            'status' => TradeListing::STATUS_ACTIVE,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function listing(array $attributes = []): TradeListing
    {
        return TradeListing::query()->create(array_merge([
            'user_id' => User::factory()->create()->id,
            'title' => 'Admin Trade Cotton',
            'slug' => 'admin-trade-cotton',
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'quantity' => 500,
            'unit' => 'bag',
            'price' => 25000,
            'currency' => 'ATT',
            'location' => 'Mandalay',
            'status' => TradeListing::STATUS_ACTIVE,
        ], $attributes));
    }
}
