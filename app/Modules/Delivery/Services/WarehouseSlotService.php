<?php

namespace App\Modules\Delivery\Services;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\WarehouseSlot;
use Illuminate\Support\Carbon;

class WarehouseSlotService
{
    /**
     * Slots for the next N days, created on demand so a partner does not have
     * to publish their pickup windows before the first booking arrives.
     *
     * @return list<array<string, mixed>>
     */
    public function available(CourierPartner $partner, ?string $date = null, ?int $days = null): array
    {
        $days = max(1, min(14, $days ?? (int) config('delivery.warehouse.days_ahead', 7)));
        $first = $date !== null && $date !== ''
            ? Carbon::parse($date)->startOfDay()
            : now()->startOfDay();
        $last = $first->copy()->addDays($days - 1)->endOfDay();

        $this->generate($partner, $first, $last);

        // A window whose end has passed is never generated, but one that has
        // merely started is still open for the day. book() refuses those, so
        // the picker must not offer them either.
        return WarehouseSlot::query()
            ->where('courier_partner_id', $partner->id)
            ->whereBetween('starts_at', [$first, $last])
            ->where('starts_at', '>', now())
            ->orderBy('starts_at')
            ->get()
            ->map(fn (WarehouseSlot $slot) => $this->describe($slot))
            ->values()
            ->all();
    }

    public function describe(WarehouseSlot $slot): array
    {
        return [
            'id' => $slot->id,
            'date' => $slot->starts_at->toDateString(),
            'starts_at' => $slot->starts_at->toIso8601String(),
            'ends_at' => $slot->ends_at->toIso8601String(),
            'label' => $slot->starts_at->format('D, M j').' · '.$slot->starts_at->format('H:i').'–'.$slot->ends_at->format('H:i'),
            'capacity' => $slot->capacity,
            'booked' => $slot->booked,
            'remaining' => $slot->remaining(),
            'full' => $slot->isFull(),
        ];
    }

    public function book(int $slotId, CourierPartner $partner): WarehouseSlot
    {
        $slot = WarehouseSlot::query()
            ->whereKey($slotId)
            ->where('courier_partner_id', $partner->id)
            ->lockForUpdate()
            ->first();

        if ($slot === null) {
            abort(422, 'Choose an available pickup slot for this courier.');
        }

        if ($slot->starts_at->isPast()) {
            abort(422, 'That pickup slot has already started.');
        }

        if ($slot->isFull()) {
            abort(422, 'That pickup slot is fully booked.');
        }

        $slot->forceFill(['booked' => $slot->booked + 1])->save();

        return $slot;
    }

    public function release(?WarehouseSlot $slot): void
    {
        if ($slot === null) {
            return;
        }

        $locked = WarehouseSlot::query()->whereKey($slot->getKey())->lockForUpdate()->first();

        if ($locked !== null && $locked->booked > 0) {
            $locked->forceFill(['booked' => $locked->booked - 1])->save();
        }
    }

    private function generate(CourierPartner $partner, Carbon $first, Carbon $last): void
    {
        if (! $partner->isActive()) {
            return;
        }

        $capacity = max(1, (int) config('delivery.warehouse.slot_capacity', 10));
        $windows = (array) config('delivery.warehouse.windows', []);
        $cursor = $first->copy()->startOfDay();

        while ($cursor->lte($last)) {
            foreach ($windows as $window) {
                [$startTime, $endTime] = [(string) ($window[0] ?? '09:00'), (string) ($window[1] ?? '12:00')];
                $startsAt = $cursor->copy()->setTimeFromTimeString($startTime);
                $endsAt = $cursor->copy()->setTimeFromTimeString($endTime);

                if ($endsAt->isPast()) {
                    continue;
                }

                WarehouseSlot::query()->firstOrCreate(
                    [
                        'courier_partner_id' => $partner->id,
                        'starts_at' => $startsAt,
                    ],
                    [
                        'ends_at' => $endsAt,
                        'capacity' => $capacity,
                    ],
                );
            }

            $cursor->addDay();
        }
    }
}
