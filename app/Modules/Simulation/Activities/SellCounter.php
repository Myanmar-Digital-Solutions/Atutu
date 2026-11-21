<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\FulfillmentService;
use App\Modules\Simulation\Activities\Concerns\Shopfront;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A shop keeper or a pharmacy assistant minds the counter: a neighbour comes in,
 * picks something off the shelf and pays for it in the app.
 *
 * Stock moves through the Shop's own inventory leg and the money through the
 * buyer's wallet, so a sale here is indistinguishable from a member's order —
 * which is the point of driving the module instead of writing a number down.
 */
class SellCounter extends SimActivity
{
    use Shopfront;
    use Townsquare;

    public function __construct(private readonly FulfillmentService $fulfillments) {}

    public function key(): string
    {
        return 'work.shop.counter';
    }

    public function title(): string
    {
        return 'mind the counter';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'shop';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['retailer', 'pharmacy assistant'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 16, Needs::SOCIAL => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['frugal' => .85, 'industrious' => .8];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[8, 20]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 10000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'The shutter is down for today.';
        }

        $vendor = $this->counter($citizen, Vendor::TYPE_SHOP);

        if ($vendor === null) {
            return 'No counter is open.';
        }

        $goods = $this->goods($vendor, $ctx, 'shelf');

        if ($goods === null) {
            return 'The shelves are empty.';
        }

        $buyer = $this->friend($citizen, $ctx);

        if ($buyer?->user === null) {
            return 'No customer came in.';
        }

        return $this->buyerCanPay($buyer, $this->askingPrice($goods), $ctx)
            ? null
            : $buyer->user->displayName().' had to put it back.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $vendor = $this->counter($citizen, Vendor::TYPE_SHOP);
        $goods = $vendor === null ? null : $this->goods($vendor, $ctx, 'shelf');
        $buyer = $this->friend($citizen, $ctx);

        if ($vendor === null || $goods === null || $buyer?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No sale came over the counter.');
        }

        $sale = $this->sellTo($buyer, $ctx, $goods);

        if ($sale === null) {
            return ActivityOutcome::skipped($this->title(), $buyer->user->displayName().' had to put it back.');
        }

        [$order] = $sale;

        // The checkout already moved the ticket to processing; the keeper's own
        // step is the hand-over across the counter.
        $this->fulfillments->updateForVendor($order, $vendor, [
            'status' => VendorShipment::STATUS_COMPLETED,
            'note' => 'Bagged and handed over.',
        ], $citizen->user);

        $citizen->putAsset('sales_today', (int) $citizen->asset('sales_today', 0) + 1);

        return ActivityOutcome::acted(
            title: 'sold '.$goods->name.' to '.$buyer->user->displayName(),
            entityType: Order::class,
            entityId: $order->id,
            counterpartyUserId: $buyer->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $goods->name,
                'order' => $order->number,
                'paid' => (int) $order->total,
                'customer' => $buyer->user->displayName(),
            ],
        );
    }
}
