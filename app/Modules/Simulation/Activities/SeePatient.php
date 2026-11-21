<?php

namespace App\Modules\Simulation\Activities;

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
use Illuminate\Support\Carbon;

/**
 * A doctor sees a patient at their own clinic: the neighbour books a slot, the
 * doctor checks them in, completes the consultation and the platform pays out.
 *
 * The money already moved inside the booking service — guest debited on booking,
 * provider credited on settle — so this activity reports no amount of its own.
 */
class SeePatient extends SimActivity
{
    use Townsquare;

    public function __construct(private readonly WellnessBookingService $wellness) {}

    public function key(): string
    {
        return 'work.clinic.consult';
    }

    public function title(): string
    {
        return 'see a patient';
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
        return ['doctor'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 45;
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
        return ['industrious' => .8, 'punctual' => .8, 'social' => .5];
    }

    public function hours(): array
    {
        return [[8, 19]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 20000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 3) {
            return 'Enough patients for one day.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour to treat.';
        }

        if ($this->clinic($citizen) === null) {
            return 'No clinic set up yet.';
        }

        return null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $patient = $this->friend($citizen, $ctx);
        $clinic = $this->clinic($citizen);

        if ($patient?->user === null || $citizen->user === null || $clinic === null) {
            return ActivityOutcome::skipped($this->title(), 'No one to treat.');
        }

        [$venue, $service] = $clinic;
        $slot = $this->slotFor($ctx);

        if ($slot === null) {
            return ActivityOutcome::skipped($this->title(), 'No consultation slot left today.');
        }

        $complaints = ['a fever for two days', 'a stubborn cough', 'high blood pressure', 'a back strain', 'a sore throat', 'a follow-up check'];

        $appointment = $this->wellness->create($patient->user, $venue, $service, [
            'appointment_date' => $ctx->now->toDateString(),
            'start_time' => $slot,
            'notes' => 'Came in for '.$ctx->rng->pick('complaint', $complaints).'.',
        ]);

        $this->wellness->checkIn($appointment, $citizen->user);
        $this->wellness->complete($appointment, $citizen->user);

        return ActivityOutcome::acted(
            title: 'treated '.$patient->user->displayName(),
            entityType: WellnessAppointment::class,
            entityId: $appointment->id,
            counterpartyUserId: $patient->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'patient' => $patient->user->displayName(),
                'fee' => (int) $appointment->total,
                'reference' => $appointment->reference,
            ],
        );
    }

    /**
     * @return array{0: WellnessVenue, 1: WellnessService}|null
     */
    private function clinic(SimCitizen $citizen): ?array
    {
        if ($citizen->user === null) {
            return null;
        }

        $venue = WellnessVenue::query()->where('provider_user_id', $citizen->user->id)->published()->first();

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

    /**
     * The next consultation slot the clinic is still open for.
     *
     * The slot list is anchored on the venue's opening hours; a moment the
     * booking service would call "already passed" is skipped, which is what keeps
     * a replayed day from booking appointments in its own past.
     */
    private function slotFor(SimContext $ctx): ?string
    {
        $step = max(15, (int) config('atutu.wellness.slot_minutes', 30));
        $minuteOfDay = $ctx->minuteOfDay();
        $slot = (intdiv($minuteOfDay, $step) + 1) * $step;
        $hour = intdiv($slot, 60);

        if ($hour < 8 || $hour >= 20) {
            return null;
        }

        return Carbon::parse($ctx->now->toDateString().' 00:00')->addMinutes($slot)->format('H:i');
    }
}
