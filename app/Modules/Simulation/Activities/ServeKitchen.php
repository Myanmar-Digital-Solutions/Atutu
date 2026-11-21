<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\RestaurantOrderService;
use App\Modules\Simulation\Activities\Concerns\Shopfront;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A chef or a baker works the kitchen queue: a neighbour orders off the menu, and
 * this citizen takes the ticket, cooks it, calls it ready and hands it over.
 *
 * The buyer pays inside `CheckoutService`, which credits the vendor at the same
 * moment, so the kitchen earns the way a real tea shop does — through the ticket,
 * not through anything this activity invents.
 */
class ServeKitchen extends SimActivity
{
    use Shopfront;
    use Townsquare;

    /** @var list<string> */
    private const QUEUE = [
        VendorShipment::STATUS_ACCEPTED,
        VendorShipment::STATUS_PREPARING,
        VendorShipment::STATUS_READY,
        VendorShipment::STATUS_COMPLETED,
    ];

    public function __construct(private readonly RestaurantOrderService $kitchen) {}

    public function key(): string
    {
        return 'work.kitchen.serve';
    }

    public function title(): string
    {
        return 'cook to order';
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
        return ['chef', 'baker'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 120;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 18, Needs::SOCIAL => 5];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .85, 'frugal' => .6];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[8, 21]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 12000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Two services are enough for one day.';
        }

        $vendor = $this->counter($citizen, Vendor::TYPE_RESTAURANT);

        if ($vendor === null) {
            return 'No kitchen is trading.';
        }

        $dish = $this->goods($vendor, $ctx, 'dish');

        if ($dish === null) {
            return 'Nothing is on the menu.';
        }

        $diner = $this->friend($citizen, $ctx);

        if ($diner?->user === null) {
            return 'No one ordered today.';
        }

        return $this->buyerCanPay($diner, $this->askingPrice($dish), $ctx)
            ? null
            : $diner->user->displayName().' could not afford a meal.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $vendor = $this->counter($citizen, Vendor::TYPE_RESTAURANT);
        $dish = $vendor === null ? null : $this->goods($vendor, $ctx, 'dish');
        $diner = $this->friend($citizen, $ctx);

        if ($vendor === null || $dish === null || $diner?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No order came in.');
        }

        $sale = $this->sellTo($diner, $ctx, $dish);

        if ($sale === null) {
            return ActivityOutcome::skipped($this->title(), $diner->user->displayName().' could not afford a meal.');
        }

        [$order] = $sale;

        foreach (self::QUEUE as $status) {
            $this->kitchen->transition($order, $vendor, [
                'status' => $status,
                'note' => $status === VendorShipment::STATUS_COMPLETED
                    ? 'Collected at the counter.'
                    : ucfirst($status).' — '.$dish->name.'.',
            ], $citizen->user);
        }

        return ActivityOutcome::acted(
            title: 'cooked '.$dish->name.' for '.$diner->user->displayName(),
            entityType: Order::class,
            entityId: $order->id,
            counterpartyUserId: $diner->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -12, Needs::HUNGER => -8],
            metadata: [
                'subject' => $dish->name,
                'ticket' => $order->number,
                'paid' => (int) $order->total,
                'diner' => $diner->user->displayName(),
            ],
        );
    }
}
