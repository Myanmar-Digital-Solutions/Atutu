<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Dining\Services\DiningReservationService;
use App\Modules\Simulation\Activities\Concerns\Seating;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A waiter works somebody else's dining room: a neighbour is seated, served and let
 * out, and the only money that reaches the waiter is the note left on the table.
 *
 * The reservation belongs to the restaurant — the deposit is debited from the guest
 * and settles to the venue's provider — so this activity reports no amount either.
 * Tips are cash, so they join the courier's fee in `cash_in_hand` rather than the
 * wallet, and the ledger stays flat.
 */
class SeatTable extends SimActivity
{
    use Seating;
    use Townsquare;

    /** @var list<string> */
    private const REQUESTS = [
        'A table away from the kitchen door.',
        'Something to share, and a hot tea.',
        'A quiet corner if there is one.',
        'We are in a hurry after eight.',
    ];

    public function __construct(private readonly DiningReservationService $dining) {}

    public function key(): string
    {
        return 'work.dining.table';
    }

    public function title(): string
    {
        return 'wait tables';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'dining';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['waiter'];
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
        return [Needs::MONEY => 14, Needs::SOCIAL => 8];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .75, 'industrious' => .6, 'punctual' => .5];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[10, 22]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 4000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 3) {
            return 'Three sittings is a long day on the floor.';
        }

        $venue = $this->employerVenue($citizen, $ctx);

        if ($venue === null) {
            return 'No restaurant in town has a shift for them.';
        }

        if ($this->seatMoment($ctx) === null) {
            return 'The dining room is closed for today.';
        }

        $guest = $this->friend($citizen, $ctx);

        if ($guest?->user === null) {
            return 'No neighbour is dining out.';
        }

        return $this->guestCanPay($guest, $ctx, (int) $venue->deposit_amount)
            ? null
            : $guest->user->displayName().' could not cover the deposit.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $venue = $this->employerVenue($citizen, $ctx);
        $guest = $this->friend($citizen, $ctx);
        $moment = $this->seatMoment($ctx);

        if ($venue === null || $guest?->user === null || $citizen->user === null || $moment === null) {
            return ActivityOutcome::skipped($this->title(), 'The floor stayed empty.');
        }

        [$date, $time] = $moment;

        if (! $this->guestCanPay($guest, $ctx, (int) $venue->deposit_amount)) {
            return ActivityOutcome::skipped($this->title(), $guest->user->displayName().' could not cover the deposit.');
        }

        $reservation = $this->dining->create($guest->user, $venue, [
            'reservation_date' => $date,
            'reservation_time' => $time,
            'party_size' => $ctx->rng->between('party', 2, 4),
            'guest_phone' => $guest->user->phone,
            'special_requests' => (string) ($ctx->rng->pick('request', self::REQUESTS) ?? self::REQUESTS[0]),
        ]);

        $this->dining->seat($reservation, $citizen->user);
        $reservation = $this->dining->complete($reservation, $citizen->user);

        $tip = $ctx->rng->between('tip', 1500, 6000);
        $citizen->putAsset('cash_in_hand', (int) $citizen->asset('cash_in_hand', 0) + $tip);

        return ActivityOutcome::acted(
            title: 'served '.$guest->user->displayName().' at '.$venue->name,
            entityType: DiningReservation::class,
            entityId: $reservation->id,
            counterpartyUserId: $guest->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -12],
            metadata: [
                'venue' => $venue->name,
                'table' => $reservation->table?->name,
                'sitting' => $reservation->reservation_date.' '.$reservation->reservation_time,
                'tip_cash' => $tip,
                'reference' => $reservation->reference,
            ],
        );
    }

    /**
     * The guest is the one the module will charge, so their own free balance decides
     * whether the booking is possible at all.
     */
    private function guestCanPay(SimCitizen $guest, SimContext $ctx, int $deposit): bool
    {
        return $deposit <= 0 || $ctx->money->spendable($guest) >= $deposit;
    }
}
