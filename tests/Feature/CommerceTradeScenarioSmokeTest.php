<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Order;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Wallet\Models\WalletTransaction;
use Database\Seeders\CommerceFlowSeeder;
use Database\Seeders\TradeFlowSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The seeded end-to-end scenarios (TD-33), proven from the rows they leave behind.
 *
 * The flows themselves are covered in `CommerceTest` and `TradeOrderTest`; what
 * was missing was proof that the seeders — the same classes `db:seed` runs —
 * write the scenario they promise: paid orders with wallet legs, escrow parked at
 * both of its stops, and a ledger that still verifies underneath. A second run
 * must add nothing, because seeders are re-run far more often than they are read.
 */
class CommerceTradeScenarioSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_commerce_scenario_lands_a_paid_order_and_a_standing_one(): void
    {
        $this->seed(CommerceFlowSeeder::class);

        $this->assertSame(2, Order::query()->count());

        $paid = Order::query()->where('payment_status', Order::PAYMENT_PAID)->sole();
        $standing = Order::query()->where('payment_status', Order::PAYMENT_UNPAID)->sole();

        $this->assertSame(2, (int) $paid->items()->sole()->quantity);
        $this->assertGreaterThan(0, $paid->events()->count());
        $this->assertGreaterThan(0, WalletTransaction::query()->count());

        // The wallet settled it inside placement, so no payment window is left
        // to chase; the standing order still has one.
        $this->assertNull($paid->payment_due_at);
        $this->assertNotNull($standing->payment_due_at);
    }

    public function test_the_trade_scenario_funds_escrow_and_settles_one_deal(): void
    {
        $this->seed(TradeFlowSeeder::class);

        $this->assertSame(2, TradeRfq::query()->count());
        $this->assertSame(2, TradeQuote::query()->count());
        $this->assertSame(2, TradeOrder::query()->count());

        $this->assertSame(1, TradeEscrowHold::query()->where('status', TradeEscrowHold::STATUS_FUNDED)->count());
        $this->assertSame(1, TradeEscrowHold::query()->where('status', TradeEscrowHold::STATUS_RELEASED)->count());
    }

    public function test_the_seeded_money_still_books_as_double_entry_and_a_rerun_adds_nothing(): void
    {
        $this->seed(CommerceFlowSeeder::class);
        $this->seed(TradeFlowSeeder::class);

        $this->artisan('ledger:verify')->assertExitCode(0);

        $this->seed(CommerceFlowSeeder::class);
        $this->seed(TradeFlowSeeder::class);

        $this->assertSame(2, Order::query()->count());
        $this->assertSame(2, TradeOrder::query()->count());
        $this->assertSame(2, TradeEscrowHold::query()->count());

        $this->artisan('ledger:verify')->assertExitCode(0);
    }
}
