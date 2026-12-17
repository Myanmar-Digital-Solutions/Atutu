<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Services\DeliveryService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\PersonaCatalog;
use App\Modules\Simulation\Support\SimContext;

/**
 * A courier runs one delivery: a neighbour ships a parcel, the courier takes it
 * from the pickup address to the dropoff and hands it over. The same run is what a
 * lorry driver or a logistics operator spends their day on, so all three trades
 * claim it.
 *
 * The run is booked cash-on-delivery, so the fee rides in the courier's pocket
 * until it reaches the partner — the same off-ledger treatment a Marketplace
 * sale gets, because the courier is carrying notes, not a wallet balance.
 */
class DeliverParcel extends SimActivity
{
    use Townsquare;

    /** @var list<array{parcel: string, min: int, max: int}> */
    private const PARCELS = [
        ['parcel' => 'a bag of Longyi fabric', 'min' => 3, 'max' => 6],
        ['parcel' => 'a box of mobile phones', 'min' => 1, 'max' => 2],
        ['parcel' => 'a tin of tea leaves', 'min' => 4, 'max' => 9],
        ['parcel' => 'a carton of skincare sets', 'min' => 2, 'max' => 4],
        ['parcel' => 'a bundle of documents', 'min' => 1, 'max' => 1],
        ['parcel' => 'a rice cooker shipment', 'min' => 6, 'max' => 10],
    ];

    public function __construct(private readonly DeliveryService $deliveries) {}

    public function key(): string
    {
        return 'work.courier.deliver';
    }

    public function title(): string
    {
        return 'run a delivery';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'delivery';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['courier', 'lorry driver', 'logistics operator'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 60;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 15, Needs::SOCIAL => 3];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .9, 'punctual' => .6];
    }

    public function hours(): array
    {
        return [[8, 20]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 12000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Two runs is a full day on the bike.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour has a parcel to send.';
        }

        if ($this->partners($ctx) === []) {
            return 'No courier partner is taking parcels.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $sender = $this->friend($citizen, $ctx);
        $run = $this->usedToday($citizen, $ctx);
        $parcel = $ctx->rng->pick('parcel:'.$run, self::PARCELS);

        if ($sender?->user === null || $citizen->user === null || $parcel === null) {
            return ActivityOutcome::skipped($this->title(), 'No parcel to carry.');
        }

        $partner = $ctx->rng->pick('partner:'.$run, $this->partners($ctx));

        if ($partner === null) {
            return ActivityOutcome::skipped($this->title(), 'No courier partner available.');
        }

        $pickupArea = (string) $sender->personaValue('home_area', 'Yangon');
        $dropArea = (string) PersonaCatalog::HOME_AREAS[$ctx->rng->between('droparea:'.$run, 0, count(PersonaCatalog::HOME_AREAS) - 1)];
        [$dropLat, $dropLng] = PersonaCatalog::coordinatesFor($dropArea, $ctx->rng->drift('drop_lat:'.$run) * 0.01, $ctx->rng->drift('drop_lng:'.$run) * 0.01);
        $recipient = PersonaCatalog::GIVEN_NAMES[$ctx->rng->between('rcname:'.$run, 0, count(PersonaCatalog::GIVEN_NAMES) - 1)].' '
            .PersonaCatalog::FAMILY_NAMES[$ctx->rng->between('rcfamily:'.$run, 0, count(PersonaCatalog::FAMILY_NAMES) - 1)];

        $quote = $this->deliveries->quote([
            'courier_partner_id' => $partner['id'],
            'service' => 'standard',
            'size' => 'small',
            'weight_kg' => $ctx->rng->between('weight:'.$run, (int) $parcel['min'], (int) $parcel['max']),
            'pickup_lat' => $sender->personaValue('home_lat'),
            'pickup_lng' => $sender->personaValue('home_lng'),
            'dropoff_lat' => $dropLat,
            'dropoff_lng' => $dropLng,
        ]);

        $delivery = $this->deliveries->create($sender->user, [
            'pickup_name' => $sender->user->displayName(),
            'pickup_phone' => $sender->user->phone,
            'pickup_address' => $pickupArea.', Yangon',
            'pickup_lat' => $sender->personaValue('home_lat'),
            'pickup_lng' => $sender->personaValue('home_lng'),
            'dropoff_name' => $recipient,
            'dropoff_phone' => '09'.$ctx->rng->between('rcphone:'.$run, 700000000, 999999999),
            'dropoff_address' => $dropArea.', Yangon',
            'dropoff_lat' => $dropLat,
            'dropoff_lng' => $dropLng,
            'parcel_type' => 'parcel',
            'declared_value' => $ctx->rng->between('declared:'.$run, 30000, 200000),
            'payment_method' => 'cod',
            'notes' => 'Handle with care — call before arriving.',
        ], $quote);

        $delivery = $this->deliveries->accept($delivery, $citizen->user, [
            'driver_name' => $citizen->user->displayName(),
            'driver_phone' => $citizen->user->phone,
        ]);
        $delivery = $this->deliveries->pickup($delivery, $citizen->user, ['note' => 'Collected from '.$pickupArea.'.']);
        $delivery = $this->deliveries->transit($delivery, $citizen->user, 'On the way to '.$dropArea.'.');
        $delivery = $this->deliveries->arrive($delivery, $citizen->user, 'At the gate in '.$dropArea.'.');
        $delivery = $this->deliveries->deliver($delivery, $citizen->user, [
            'recipient_name' => $recipient,
            'notes' => 'Handed over in person, cash collected.',
        ]);

        $fee = (int) $delivery->fee;
        $citizen->putAsset('cash_in_hand', (int) $citizen->asset('cash_in_hand', 0) + $fee);

        return ActivityOutcome::acted(
            title: 'delivered '.$parcel['parcel'].' to '.$dropArea,
            entityType: Delivery::class,
            entityId: $delivery->id,
            counterpartyUserId: $sender->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'parcel' => $parcel['parcel'],
                'from' => $pickupArea,
                'to' => $dropArea,
                'cod_cash' => $fee,
                'code' => $delivery->code,
            ],
        );
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function partners(SimContext $ctx): array
    {
        return $ctx->memo('courier-partners', fn (): array => array_map(
            static fn (array $partner): array => ['id' => (int) $partner['id'], 'name' => (string) $partner['name']],
            $this->deliveries->couriers(),
        ));
    }
}
