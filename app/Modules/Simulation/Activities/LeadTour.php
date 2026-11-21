<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Tours\Services\TourBookingService;

/**
 * A travel guide takes a neighbour out to see the town: the guest buys a place on
 * the guide's own departure, the walk happens and the payout settles afterwards.
 *
 * Tours are published by an operator, not invented mid-tick, so this activity only
 * ever reads the guide's schedule — a guide with nothing on sale stays home, which
 * is the honest answer rather than a row the module would never have accepted.
 */
class LeadTour extends SimActivity
{
    use Townsquare;

    /** @var list<string> */
    private const NOTES = [
        'We would like to move slowly and take photos.',
        'One of us is vegetarian, if that is possible.',
        'First time in the city, please show us the usual.',
        'We would rather avoid the midday heat.',
    ];

    public function __construct(private readonly TourBookingService $tours) {}

    public function key(): string
    {
        return 'work.tour.lead';
    }

    public function title(): string
    {
        return 'lead a tour';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'tours';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['tour guide'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 240;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 15, Needs::SOCIAL => 12, Needs::GROWTH => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .9, 'curious' => .7, 'punctual' => .6];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[7, 18]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 30000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One group a day is enough walking.';
        }

        $trip = $this->trip($citizen, $ctx);

        if ($trip === null) {
            return 'Nothing is on sale on their schedule.';
        }

        $guest = $this->friend($citizen, $ctx);

        if ($guest?->user === null) {
            return 'No neighbour wants to come along.';
        }

        [$tour, $departure] = $trip;
        $total = $this->priceFor($tour, $departure, $this->places($tour, $ctx));

        return $ctx->money->spendable($guest) >= $total
            ? null
            : $guest->user->displayName().' could not afford a place on the tour.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $trip = $this->trip($citizen, $ctx);
        $guest = $this->friend($citizen, $ctx);

        if ($trip === null || $guest?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'The group never met.');
        }

        [$tour, $departure] = $trip;
        $places = $this->places($tour, $ctx);

        if ($ctx->money->spendable($guest) < $this->priceFor($tour, $departure, $places)) {
            return ActivityOutcome::skipped($this->title(), $guest->user->displayName().' could not afford a place.');
        }

        $booking = $this->tours->create($guest->user, $tour, $departure, [
            'participants' => $places,
            'contact_phone' => $guest->user->phone,
            'notes' => (string) ($ctx->rng->pick('note', self::NOTES) ?? self::NOTES[0]),
        ]);

        $booking = $this->tours->complete($booking, $citizen->user);

        return ActivityOutcome::acted(
            title: 'showed '.$guest->user->displayName().' around on '.$tour->title,
            entityType: TourBooking::class,
            entityId: $booking->id,
            counterpartyUserId: $guest->user_id,
            durationMinutes: max(60, (int) $tour->duration_minutes),
            satisfied: $this->satisfies() + [Needs::ENERGY => -14],
            metadata: [
                'tour' => $tour->title,
                'guest' => $guest->user->displayName(),
                'places' => $places,
                'paid' => (int) $booking->total,
                'reference' => $booking->reference,
            ],
        );
    }

    /**
     * The guide's next bookable departure, if they have one.
     *
     * `isOnSale()` measures against the server clock, so a replayed day cannot put
     * travellers on a coach that already left.
     *
     * @return array{0: Tour, 1: TourDeparture}|null
     */
    private function trip(SimCitizen $citizen, SimContext $ctx): ?array
    {
        return $ctx->memo('tour-trip:'.$citizen->id, function () use ($citizen): ?array {
            if ($citizen->user === null) {
                return null;
            }

            $tour = Tour::query()
                ->where('provider_user_id', $citizen->user->id)
                ->published()
                ->latest('id')
                ->first();

            if ($tour === null) {
                return null;
            }

            $departure = TourDeparture::query()
                ->where('tour_id', $tour->id)
                ->where('status', TourDeparture::STATUS_SCHEDULED)
                ->where('starts_at', '>', now())
                ->orderBy('starts_at')
                ->first();

            return $departure === null || ! $departure->isOnSale() ? null : [$tour, $departure];
        });
    }

    /**
     * How many places this booking takes: one for the guest and, on a whim, a
     * partner — never more than the tour or the platform allows.
     */
    private function places(Tour $tour, SimContext $ctx): int
    {
        $max = min((int) $tour->max_participants, (int) config('atutu.tours.max_per_order', 10));

        return $max < 2 ? 1 : $ctx->rng->between('places', 1, 2);
    }

    /**
     * The bill the module will hand the guest, estimated the same way the service
     * quotes it so the affordability check matches the real debit.
     */
    private function priceFor(Tour $tour, TourDeparture $departure, int $places): int
    {
        $subtotal = (int) ($departure->priceFor() ?: $tour->base_price) * max(1, $places);

        return $subtotal + intdiv($subtotal * max(0, (int) config('atutu.tours.service_fee_bps', 0)), 10000);
    }
}
