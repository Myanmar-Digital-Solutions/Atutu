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
 * A tea shop owner hosts a booking: a neighbour reserves a table, the owner seats
 * them, the meal finishes and the deposit settles into the owner's wallet.
 *
 * The money legs are the Dining module's — the guest is debited on booking and the
 * provider credited on settle, after the platform fee — so this activity reports no
 * amount of its own and only says who was seated where.
 */
class RunTeahouse extends SimActivity
{
    use Seating;
    use Townsquare;

    public function __construct(private readonly DiningReservationService $dining) {}

    public function key(): string
    {
        return 'work.teahouse.host';
    }

    public function title(): string
    {
        return 'host the dining room';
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
        return ['restaurateur'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 150;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 16, Needs::SOCIAL => 10];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['social' => .8, 'frugal' => .6];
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
        return 6000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Two sittings fill the evening.';
        }

        $venue = $this->ownVenue($citizen);
        $guest = $this->friend($citizen, $ctx);
        $moment = $this->seatMoment($ctx);

        if ($moment === null) {
            return "Tonight's service has passed.";
        }

        if ($venue === null) {
            return 'No teahouse to open.';
        }

        if ($guest?->user === null) {
            return 'No neighbour wants a table.';
        }

        return $this->guestCanPay($guest, $ctx, (int) $venue->deposit_amount)
            ? null
            : $guest->user->displayName().' could not cover the deposit.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $venue = $this->ownVenue($citizen);
        $guest = $this->friend($citizen, $ctx);
        $moment = $this->seatMoment($ctx);

        if ($venue === null || $guest?->user === null || $citizen->user === null || $moment === null) {
            return ActivityOutcome::skipped($this->title(), 'The tables stayed empty.');
        }

        [$date, $time] = $moment;
        $deposit = (int) $venue->deposit_amount;

        if (! $this->guestCanPay($guest, $ctx, $deposit)) {
            return ActivityOutcome::skipped($this->title(), $guest->user->displayName().' could not cover the deposit.');
        }

        $reservation = $this->dining->create($guest->user, $venue, [
            'reservation_date' => $date,
            'reservation_time' => $time,
            'party_size' => 2,
            'guest_phone' => $guest->user->phone,
            'special_requests' => 'A quiet corner, if there is one.',
        ]);

        $this->dining->seat($reservation, $citizen->user);
        $reservation = $this->dining->complete($reservation, $citizen->user);

        return ActivityOutcome::acted(
            title: 'seated '.$guest->user->displayName().' at '.$venue->name,
            entityType: DiningReservation::class,
            entityId: $reservation->id,
            counterpartyUserId: $guest->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -10],
            metadata: [
                'subject' => $venue->name,
                'guest' => $guest->user->displayName(),
                'table' => $reservation->table?->name,
                'sitting' => $reservation->reservation_date.' '.$reservation->reservation_time,
                'deposit' => $deposit,
                'reference' => $reservation->reference,
            ],
        );
    }

    private function guestCanPay(SimCitizen $guest, SimContext $ctx, int $deposit): bool
    {
        return $deposit <= 0 || $ctx->money->spendable($guest) >= $deposit;
    }
}
