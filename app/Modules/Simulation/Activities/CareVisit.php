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
use App\Modules\Wellness\Services\WellnessBookingService;

/**
 * A nurse runs a round: a neighbour comes to the clinic, gets checked over and
 * booked in, and the platform settles the visit to the practice.
 *
 * The money legs belong to the wellness module — the patient is debited when the
 * appointment is made and the provider credited when it is completed — so this
 * activity reports no amount of its own, only who was treated.
 */
class CareVisit extends SimActivity
{
    use Clinic;
    use Townsquare;

    /** @var list<string> */
    private const VISITS = [
        'a blood-pressure check',
        'a dressing change',
        'a diabetes follow-up',
        'a post-operation check',
        'an injection course',
        'a wound review',
    ];

    public function __construct(private readonly WellnessBookingService $wellness) {}

    public function key(): string
    {
        return 'work.clinic.nursing';
    }

    public function title(): string
    {
        return 'run a nursing round';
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
        return ['nurse'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 30;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::SOCIAL => 6];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .85, 'punctual' => .8, 'social' => .5];
    }

    /**
     * Morning and evening rounds, with the afternoon off.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[7, 12], [14, 20]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 10000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 3) {
            return 'Three visits is a full round.';
        }

        $practice = $this->practice($citizen);

        if ($practice === null) {
            return 'No nursing practice is open.';
        }

        [, $service] = $practice;

        if ($this->nextSlot($this->wellness, $service, $ctx) === null) {
            return 'No appointment time is left today.';
        }

        $patient = $this->friend($citizen, $ctx);

        if ($patient?->user === null) {
            return 'No neighbour needs looking after.';
        }

        $fee = $this->priceOf($service);

        return $fee <= 0 || $ctx->money->spendable($patient) >= $fee
            ? null
            : $patient->user->displayName().' could not cover the visit.';
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $practice = $this->practice($citizen);
        $patient = $this->friend($citizen, $ctx);

        if ($practice === null || $patient?->user === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No one came to the clinic.');
        }

        [$venue, $service] = $practice;
        $slot = $this->nextSlot($this->wellness, $service, $ctx);

        if ($slot === null) {
            return ActivityOutcome::skipped($this->title(), 'No appointment slot left today.');
        }

        $fee = $this->priceOf($service);

        if ($fee > 0 && $ctx->money->spendable($patient) < $fee) {
            return ActivityOutcome::skipped($this->title(), $patient->user->displayName().' could not cover the visit.');
        }

        $visit = (string) ($ctx->rng->pick('visit', self::VISITS) ?? self::VISITS[0]);

        $appointment = $this->wellness->create($patient->user, $venue, $service, [
            'appointment_date' => $this->slotDate($ctx, (int) config('atutu.wellness.advance_days', 90))->toDateString(),
            'start_time' => $slot,
            'guest_phone' => $patient->user->phone,
            'notes' => 'Here for '.$visit.'.',
        ]);

        $this->wellness->checkIn($appointment, $citizen->user);
        $appointment = $this->wellness->complete($appointment, $citizen->user);

        return ActivityOutcome::acted(
            title: 'cared for '.$patient->user->displayName(),
            entityType: WellnessAppointment::class,
            entityId: $appointment->id,
            counterpartyUserId: $patient->user_id,
            durationMinutes: max(15, (int) $service->duration_minutes),
            satisfied: $this->satisfies() + [Needs::ENERGY => -6],
            metadata: [
                'patient' => $patient->user->displayName(),
                'visit' => $visit,
                'practice' => $venue->name,
                'fee' => (int) $appointment->total,
                'reference' => $appointment->reference,
            ],
        );
    }
}
