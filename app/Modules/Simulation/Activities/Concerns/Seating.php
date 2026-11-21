<?php

namespace App\Modules\Simulation\Activities\Concerns;

use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\SimContext;
use Illuminate\Support\Carbon;

/**
 * The dining room: its seating times and the citizen who holds the keys.
 *
 * A restaurant and the waiter working it need the same arithmetic — which seating
 * slot has not passed yet, and whose dining room is open — so it is written once
 * here. Slot times come from the module's own configuration, because the platform,
 * not the simulation, decides when a venue is open for a booking.
 */
trait Seating
{
    /**
     * @return list<string>
     */
    protected function seatTimes(): array
    {
        $step = max(15, (int) config('atutu.dining.slot_minutes', 30));
        $cursor = Carbon::parse('2000-01-01 '.(string) config('atutu.dining.open_time', '10:00'));
        $close = Carbon::parse('2000-01-01 '.(string) config('atutu.dining.close_time', '22:00'));
        $times = [];

        while ($cursor->lt($close)) {
            $times[] = $cursor->format('H:i');
            $cursor = $cursor->copy()->addMinutes($step);
        }

        return $times;
    }

    /**
     * The next sitting the dining module would actually accept.
     *
     * The module compares a seating time with the server clock, not the simulated
     * one, and only opens bookings `advance_days` ahead. So the date is the
     * simulated evening clamped into that window, and the slot is the first one on
     * it that has not already gone by. When tonight really is over, the answer is
     * null and the town goes without dessert rather than the engine inventing a
     * reservation the module would reject.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function seatMoment(SimContext $ctx): ?array
    {
        $today = now()->startOfDay();
        $latest = $today->copy()->addDays(max(1, (int) config('atutu.dining.advance_days', 60)));
        $date = $ctx->now->copy()->startOfDay()->max($today);
        $date = $date->min($latest);
        $tonight = $date->toDateString() === $today->toDateString();

        foreach ($this->seatTimes() as $time) {
            $slot = Carbon::parse($date->toDateString().' '.$time);

            if (! $tonight || $slot->gt(now())) {
                return [$date->toDateString(), $time];
            }
        }

        return null;
    }

    /**
     * The dining room this citizen owns.
     */
    protected function ownVenue(SimCitizen $citizen): ?DiningVenue
    {
        if ($citizen->user === null) {
            return null;
        }

        return DiningVenue::query()
            ->where('provider_user_id', $citizen->user->id)
            ->published()
            ->first();
    }

    /**
     * A neighbour's dining room — the one a waiter is sent to serve.
     */
    protected function employerVenue(SimCitizen $citizen, SimContext $ctx): ?DiningVenue
    {
        $employers = array_values(array_filter(
            $this->neighbours($ctx),
            fn (int $userId): bool => $userId !== (int) $citizen->user_id,
        ));

        if ($employers === []) {
            return null;
        }

        $ids = DiningVenue::query()
            ->whereIn('provider_user_id', $employers)
            ->published()
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $id = $ctx->rng->pick('venue:'.$citizen->id, $ids);

        return $id === null ? null : DiningVenue::query()->find($id);
    }
}
