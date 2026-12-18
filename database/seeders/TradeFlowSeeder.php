<?php

namespace Database\Seeders;

use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Services\EscrowService;
use App\Modules\Trade\Services\OrderService;
use App\Modules\Trade\Services\QuoteService;
use App\Modules\Trade\Services\RfqService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Seeder;

/**
 * Drives the real RFQ -> quotation -> order -> escrow pipeline through the same
 * services the HTTP layer uses, so seeded orders carry genuine audit rows,
 * escrow entries and wallet transactions instead of hand-inserted fixtures.
 *
 * Each deal is resumable by its RFQ title, so a re-run completes whatever the
 * previous run left behind instead of double-seeding.
 */
class TradeFlowSeeder extends Seeder
{
    public function run(): void
    {
        // Seeding must not depend on a running websocket server; broadcast
        // listeners still fire, the wire just goes nowhere.
        config(['broadcasting.default' => 'null']);

        $buyer = $this->user('+959200000003', 'Delta Foods Buyer', 'deltafoods');
        $seller = $this->user('+959200000001', 'Shwe Trade Co.', 'shwetrade');

        $buyerOrg = $this->organization('delta-foods-manufacturing', 'Delta Foods Manufacturing Co., Ltd');
        $sellerOrg = $this->organization('shwe-trade-co', 'Shwe Trade Co., Ltd');

        $this->member($buyerOrg, $buyer);
        $this->member($sellerOrg, $seller);

        $deals = [
            [
                'title' => 'Emata rice — 200 bags monthly supply',
                'quantity' => 200,
                'unit' => 'bag',
                'unit_price' => 72_000,
                'shipping' => 150_000,
                'settle' => true,
            ],
            [
                'title' => 'Solar home kits — 30 sets for branch rollout',
                'quantity' => 30,
                'unit' => 'set',
                'unit_price' => 285_000,
                'shipping' => 90_000,
                'settle' => false,
            ],
        ];

        $needed = array_sum(array_map(
            fn (array $deal): int => $deal['quantity'] * $deal['unit_price'] + $deal['shipping'],
            $deals,
        ));

        $this->topUp($buyer, $needed);

        foreach ($deals as $deal) {
            $this->deal($buyer, $seller, $buyerOrg, $sellerOrg, $deal);
        }
    }

    /**
     * @param  array{title: string, quantity: int, unit: string, unit_price: int, shipping: int, settle: bool}  $deal
     */
    private function deal(User $buyer, User $seller, TradeOrganization $buyerOrg, TradeOrganization $sellerOrg, array $deal): void
    {
        $rfqs = app(RfqService::class);
        $quotes = app(QuoteService::class);
        $orders = app(OrderService::class);
        $escrow = app(EscrowService::class);

        $existing = TradeRfq::query()->where('title', $deal['title'])->first();

        if ($existing !== null) {
            $order = $existing->quotes()->first()?->order;

            if ($order !== null && $deal['settle'] && $order->escrowHold !== null
                && $order->escrowHold->status === TradeEscrowHold::STATUS_FUNDED) {
                $escrow->release($buyer, $order);
            }

            return;
        }

        $rfq = $rfqs->create($buyer, $buyerOrg, [
            'title' => $deal['title'],
            'description' => 'Seeded trade flow exercising the quotation, order and escrow pipeline.',
            'category' => 'agriculture',
            'currency' => 'MMK',
            'destination_country' => 'MM',
            'destination_city' => 'Yangon',
            'incoterm' => 'DAP',
            'deadline_at' => now()->addDays(30),
            'items' => [
                ['name' => $deal['title'], 'quantity' => $deal['quantity'], 'unit' => $deal['unit']],
            ],
        ]);

        $rfqs->publish($buyer, $rfq);

        $quote = $quotes->create($seller, $sellerOrg, $rfq, [
            'incoterm' => 'DAP',
            'shipping_cost' => $deal['shipping'],
            'lead_time_days' => 14,
            'payment_terms' => 'Escrow funded before dispatch',
            'items' => [
                ['name' => $deal['title'], 'quantity' => $deal['quantity'], 'unit_price' => $deal['unit_price']],
            ],
        ]);

        $quotes->send($seller, $quote);

        $order = $orders->createFromQuote($buyer, $quote->refresh(), $rfq->refresh());

        $escrow->fund($buyer, $order);

        if ($deal['settle']) {
            $escrow->release($buyer, $order->refresh());
        }
    }

    private function topUp(User $buyer, int $needed): void
    {
        $wallets = app(WalletService::class);
        $balance = (int) $wallets->wallet($buyer)->balance;

        if ($balance >= $needed) {
            return;
        }

        $wallets->credit(
            $buyer,
            $needed * 2,
            WalletTransaction::REASON_TOPUP,
            null,
            'Trade demo float',
        );
    }

    private function user(string $phone, string $name, string $username): User
    {
        $user = User::query()->byPhone($phone)->first();

        if ($user === null) {
            $user = User::query()->create(['phone' => $phone, 'name' => $name]);
        }

        if ($user->username === null && ! User::query()->byUsername($username)->exists()) {
            $user->forceFill(['username' => $username])->save();
        }

        return $user;
    }

    private function organization(string $slug, string $name): TradeOrganization
    {
        return TradeOrganization::query()->updateOrCreate(
            ['slug' => $slug],
            [
                'kind' => 'company',
                'name' => $name,
                'legal_name' => $name,
                'country_code' => 'MM',
                'city' => 'Yangon',
                'status' => TradeOrganization::STATUS_ACTIVE,
                'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
                'verified_at' => now(),
                'require_order_approval' => false,
            ],
        );
    }

    private function member(TradeOrganization $organization, User $user): void
    {
        TradeOrganizationMember::query()->updateOrCreate(
            ['organization_id' => $organization->id, 'user_id' => $user->id],
            [
                'role' => TradeOrganizationMember::ROLE_OWNER,
                'status' => TradeOrganizationMember::STATUS_ACTIVE,
                'joined_at' => now(),
            ],
        );
    }
}
