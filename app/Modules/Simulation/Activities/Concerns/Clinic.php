<?php

namespace App\Modules\Simulation\Activities\Concerns;

use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use App\Modules\Wellness\Services\WellnessBookingService;
use Illuminate\Support\Carbon;

/**
 * The practice: the rooms a health worker owns and the appointment they can still
 * take in it.
 *
 * A doctor and a nurse see patients the same way, so the lookup is written once.
 * The slot comes from the booking service's own availability grid rather than from
 * arithmetic in here — the module owns opening hours, service length, capacity and
 * the rule that a time already gone cannot be booked, and a simulation that
 * disagrees with it would only produce a refusal.
 */
trait Clinic
{
    /**
     * The citizen's published venue and the first service on its books.
     *
     * @return array{0: WellnessVenue, 1: WellnessService}|null
     */
    protected function practice(SimCitizen $citizen): ?array
    {
        if ($citizen->user === null) {
            return null;
        }

        $venue = WellnessVenue::query()
            ->where('provider_user_id', $citizen->user->id)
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

    /**
     * The next appointment time the module would still sell on the simulated day.
     */
    protected function nextSlot(WellnessBookingService $bookings, WellnessService $service, SimContext $ctx): ?string
    {
        $date = $this->slotDate($ctx, (int) config('atutu.wellness.advance_days', 90));

        foreach ($bookings->availability($service, $date)['slots'] ?? [] as $slot) {
            if (($slot['available'] ?? false) === true) {
                return (string) $slot['time'];
            }
        }

        return null;
    }

    /**
     * What a patient is charged for a service, worked out the way the module does.
     */
    protected function priceOf(WellnessService $service): int
    {
        $price = (int) $service->price;
        $fee = intdiv($price * max(0, (int) config('atutu.wellness.service_fee_bps', 0)), 10000);

        return $price + $fee;
    }

    /**
     * The simulated date, pulled inside the window the module accepts: bookings open
     * today and close `advance_days` ahead, however far the town clock has run on.
     */
    protected function slotDate(SimContext $ctx, int $advanceDays): Carbon
    {
        $today = now()->startOfDay();
        $latest = $today->copy()->addDays(max(1, $advanceDays));

        return $ctx->now->copy()->startOfDay()->max($today)->min($latest);
    }
}
