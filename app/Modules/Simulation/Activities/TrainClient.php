<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Simulation\Activities\Concerns\Clinic;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use App\Modules\Wellness\Services\WellnessBookingService;

/**
 * A trainer or yoga instructor works a body, not a patient: a neighbour takes a
 * session at the studio, the floor is checked in and completed and the platform
 * settles the fee to the practice.
 *
 * It rides the same booking rail as the clinic, because Wellness sells gym and
 * yoga sessions exactly as it sells consultations — only the room and the language
 * change. The money legs belong to the booking service, so this activity reports no
 * amount of its own.
 */
class TrainClient extends SimActivity
{
    use Clinic;
    use Townsquare;

    /** @var list<string> */
    private const SESSIONS = [
        'a strength block on the squat rack',
        'a conditioning circuit',
        'a mobility and stretching hour',
        'a beginner hatha class',
        'a breathwork and balance session',
        'a posture correction session',
    ];

    public function __construct(private readonly WellnessBookingService $wellness) {}

    public function key(): string
    {
        return 'work.studio.train';
    }

    public function title(): string
    {
        return 'train a client';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'wellness';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['fitness trainer', 'yoga instructor'];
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
        return [Needs::MONEY => 11, Needs::SOCIAL => 6, Needs::GROWTH => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .8, 'social' => .75, 'punctual' => .7];
    }

    /**
     * Before work and after work, which is when a studio is full.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[6, 11], [16, 21]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 9000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 3) {
            return 'The class timetable is full.';
        }

        $studio = $this->studio($citizen);

        if ($studio === null) {
            return 'No studio is open yet.';
        }

        [, $service] = $studio;

        if ($this->nextSlot($this->wellness, $service, $ctx) === null) {
            return 'No session time is left today.';
        }

        $client = $this->friend($citizen, $ctx);

        if ($client?->user === null) {
            return 'No neighbour wants training.';
        }

        $fee = $this->priceOf($service);

        return $fee <= 0 || $ctx->money->spendable($client) >= $fee
            ? null
            : $client->user->displayName().' could not cover the session.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $studio = $this->studio($citizen);
        $client = $this->friend($citizen, $ctx);

        if ($studio === null || $client?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Nobody turned up to train.');
        }

        [$venue, $service] = $studio;
        $slot = $this->nextSlot($this->wellness, $service, $ctx);

        if ($slot === null) {
            return ActivityOutcome::skipped($this->title(), 'No session slot left today.');
        }

        $fee = $this->priceOf($service);

        if ($fee > 0 && $ctx->money->spendable($client) < $fee) {
            return ActivityOutcome::skipped($this->title(), $client->user->displayName().' could not cover the session.');
        }

        $session = (string) ($ctx->rng->pick('session', self::SESSIONS) ?? self::SESSIONS[0]);

        $booking = $this->wellness->create($client->user, $venue, $service, [
            'appointment_date' => $this->slotDate($ctx, (int) config('atutu.wellness.advance_days', 90))->toDateString(),
            'start_time' => $slot,
            'guest_phone' => $client->user->phone,
            'notes' => 'Booked '.$session.'.',
        ]);

        $this->wellness->checkIn($booking, $citizen->user);
        $booking = $this->wellness->complete($booking, $citizen->user);

        return ActivityOutcome::acted(
            title: 'trained '.$client->user->displayName(),
            entityType: WellnessAppointment::class,
            entityId: $booking->id,
            counterpartyUserId: $client->user_id,
            durationMinutes: max(30, (int) $service->duration_minutes),
            satisfied: $this->satisfies() + [Needs::ENERGY => -7],
            metadata: [
                'client' => $client->user->displayName(),
                'session' => $session,
                'studio' => $venue->name,
                'fee' => (int) $booking->total,
                'reference' => $booking->reference,
            ],
        );
    }

    /**
     * The studio this persona runs, if it has one and a class still on the board.
     *
     * @return array{0: WellnessVenue, 1: WellnessService}|null
     */
    private function studio(SimCitizen $citizen): ?array
    {
        if ($citizen->user === null) {
            return null;
        }

        $venue = WellnessVenue::query()
            ->where('provider_user_id', $citizen->user->id)
            ->whereIn('type', [WellnessVenue::TYPE_GYM, WellnessVenue::TYPE_YOGA])
            ->published()
            ->first();

        if ($venue === null) {
            return null;
        }

        $service = WellnessService::query()
            ->where('wellness_venue_id', $venue->id)
            ->active()
            ->orderBy('position')
            ->first();

        return $service === null ? null : [$venue, $service];
    }
}
