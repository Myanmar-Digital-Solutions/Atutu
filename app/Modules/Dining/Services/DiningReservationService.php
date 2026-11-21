<?php

namespace App\Modules\Dining\Services;

use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Dining\Models\DiningTable;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DiningReservationService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @return array{date: string, party_size: int, slots: list<array{time: string, remaining_tables: int, available: bool}>}
     */
    public function availability(DiningVenue $venue, Carbon $date, int $partySize): array
    {
        $tables = $venue->tables()
            ->where('is_active', true)
            ->where('capacity', '>=', $partySize)
            ->get();

        $reserved = DiningReservation::query()
            ->where('dining_venue_id', $venue->id)
            ->whereDate('reservation_date', $date->toDateString())
            ->whereIn('status', [DiningReservation::STATUS_CONFIRMED, DiningReservation::STATUS_SEATED])
            ->whereNotNull('dining_table_id')
            ->pluck('reservation_time', 'dining_table_id');

        $takenBySlot = [];

        foreach ($reserved as $tableId => $time) {
            $takenBySlot[(string) $time][] = (int) $tableId;
        }

        $slots = [];

        foreach ($this->slotTimes($venue) as $time) {
            $taken = $takenBySlot[$time] ?? [];
            $remaining = $tables->reject(fn (DiningTable $table): bool => in_array((int) $table->id, $taken, true))->count();

            $slots[] = [
                'time' => $time,
                'remaining_tables' => $remaining,
                'available' => $remaining > 0,
            ];
        }

        return [
            'date' => $date->toDateString(),
            'party_size' => $partySize,
            'slots' => $slots,
        ];
    }

    /**
     * @param  array{reservation_date: string, reservation_time: string, party_size: int}  $data
     * @return array<string, mixed>
     */
    public function quote(DiningVenue $venue, array $data): array
    {
        $this->assertPublished($venue);

        $deposit = (int) $venue->deposit_amount;

        return [
            'venue_id' => $venue->id,
            'currency' => $venue->currency ?: config('atutu.dining.currency', 'MMK'),
            'reservation_date' => $data['reservation_date'],
            'reservation_time' => $this->normaliseTime($data['reservation_time']),
            'party_size' => (int) $data['party_size'],
            'deposit' => $deposit,
            'total' => $deposit,
        ];
    }

    /**
     * @param  array{reservation_date: string, reservation_time: string, party_size: int, guest_name?: ?string, guest_phone?: ?string, guest_email?: ?string, special_requests?: ?string}  $data
     */
    public function create(User $guest, DiningVenue $venue, array $data): DiningReservation
    {
        $this->assertPublished($venue);

        $date = Carbon::parse($data['reservation_date'])->startOfDay();
        $time = $this->normaliseTime($data['reservation_time']);
        $partySize = (int) $data['party_size'];

        $this->assertSlot($venue, $date, $time, $partySize);

        $reservation = DB::transaction(function () use ($guest, $venue, $data, $date, $time, $partySize): DiningReservation {
            /** @var DiningVenue $lockedVenue */
            $lockedVenue = DiningVenue::query()->whereKey($venue->id)->lockForUpdate()->firstOrFail();

            $tables = DiningTable::query()
                ->where('dining_venue_id', $lockedVenue->id)
                ->where('is_active', true)
                ->where('capacity', '>=', $partySize)
                ->orderBy('capacity')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reservedTableIds = DiningReservation::query()
                ->where('dining_venue_id', $lockedVenue->id)
                ->whereDate('reservation_date', $date->toDateString())
                ->where('reservation_time', $time)
                ->whereIn('status', [DiningReservation::STATUS_CONFIRMED, DiningReservation::STATUS_SEATED])
                ->whereNotNull('dining_table_id')
                ->pluck('dining_table_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            /** @var DiningTable|null $table */
            $table = $tables->first(fn (DiningTable $table): bool => ! in_array((int) $table->id, $reservedTableIds, true));

            if ($table === null) {
                throw ValidationException::withMessages([
                    'reservation_time' => ['No table is available for that time. Try another slot.'],
                ]);
            }

            $deposit = (int) $lockedVenue->deposit_amount;
            $guestName = isset($data['guest_name']) && trim((string) $data['guest_name']) !== ''
                ? trim((string) $data['guest_name'])
                : $guest->name;

            /** @var DiningReservation $reservation */
            $reservation = DiningReservation::query()->create([
                'reference' => $this->reference(),
                'user_id' => $guest->id,
                'dining_venue_id' => $lockedVenue->id,
                'dining_table_id' => $table->id,
                'provider_user_id' => $lockedVenue->provider_user_id,
                'status' => DiningReservation::STATUS_CONFIRMED,
                'payment_status' => DiningReservation::PAYMENT_PAID,
                'reservation_date' => $date->toDateString(),
                'reservation_time' => $time,
                'party_size' => $partySize,
                'guest_name' => $guestName,
                'guest_phone' => $data['guest_phone'] ?? $guest->phone ?? null,
                'guest_email' => $data['guest_email'] ?? $guest->email ?? null,
                'special_requests' => isset($data['special_requests']) && trim((string) $data['special_requests']) !== ''
                    ? trim((string) $data['special_requests'])
                    : null,
                'deposit_amount' => $deposit,
                'total' => $deposit,
                'currency' => $lockedVenue->currency ?: config('atutu.dining.currency', 'MMK'),
                'metadata' => [
                    'venue_name' => $lockedVenue->name,
                    'table_name' => $table->name,
                    'city' => $lockedVenue->city,
                ],
            ]);

            if ($deposit > 0) {
                $this->wallets->debit(
                    $guest,
                    $deposit,
                    WalletTransaction::REASON_DINING_PAYMENT,
                    $reservation,
                    'Table reservation at '.$lockedVenue->name,
                    ['venue_id' => $lockedVenue->id, 'party_size' => $partySize],
                );
            }

            return $reservation;
        });

        $reservation->load(['venue', 'table']);

        $this->notifications->notify(
            $guest->id,
            'dining.reserved',
            'Table reserved',
            $reservation->venue?->name.' • '.$reservation->reservation_date->toDateString().' at '.$reservation->reservation_time,
            ['reservation_id' => $reservation->id, 'reference' => $reservation->reference],
        );

        if ($reservation->provider_user_id !== null) {
            $this->notifications->notify(
                $reservation->provider_user_id,
                'dining.new_reservation',
                'New table reservation',
                $reservation->guest_name.' booked a table for '.$reservation->party_size.' on '.$reservation->reservation_date->toDateString().'.',
                ['reservation_id' => $reservation->id],
            );
        }

        $this->tripAlerts->trackDiningReservation($reservation);

        return $reservation;
    }

    public function cancel(DiningReservation $reservation, User $actor, ?string $reason = null, bool $force = false): DiningReservation
    {
        if ($reservation->status === DiningReservation::STATUS_CANCELLED) {
            return $reservation;
        }

        $refundBps = $this->refundBps($reservation, $force);

        $cancelled = DB::transaction(function () use ($reservation, $actor, $reason, $refundBps): DiningReservation {
            /** @var DiningReservation $locked */
            $locked = DiningReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === DiningReservation::STATUS_CANCELLED) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->guest,
                    $refund,
                    WalletTransaction::REASON_DINING_REFUND,
                    $locked,
                    'Refund for dining reservation '.$locked->reference,
                    ['venue_id' => $locked->dining_venue_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => DiningReservation::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? DiningReservation::PAYMENT_REFUNDED : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['venue']);

        $this->notifications->notify(
            $cancelled->user_id,
            'dining.cancelled',
            'Reservation cancelled',
            'Reservation '.$cancelled->reference.' was cancelled. Refund: '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['reservation_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        if ($cancelled->provider_user_id !== null) {
            $this->notifications->notify(
                $cancelled->provider_user_id,
                'dining.cancelled',
                'Reservation cancelled',
                $cancelled->guest_name.' cancelled reservation '.$cancelled->reference.'.',
                ['reservation_id' => $cancelled->id],
            );
        }

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_DINING_RESERVATION, (int) $cancelled->id);

        return $cancelled;
    }

    public function seat(DiningReservation $reservation, User $actor): DiningReservation
    {
        if (! in_array($reservation->status, [DiningReservation::STATUS_CONFIRMED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only confirmed reservations can be seated.'],
            ]);
        }

        $reservation->forceFill([
            'status' => DiningReservation::STATUS_SEATED,
            'seated_at' => now(),
            'metadata' => array_merge($reservation->metadata ?? [], [
                'seated_by' => $actor->id,
            ]),
        ])->save();

        return $reservation;
    }

    public function complete(DiningReservation $reservation, User $actor): DiningReservation
    {
        if (! in_array($reservation->status, [DiningReservation::STATUS_CONFIRMED, DiningReservation::STATUS_SEATED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only active reservations can be completed.'],
            ]);
        }

        $reservation->forceFill([
            'status' => DiningReservation::STATUS_COMPLETED,
            'completed_at' => now(),
            'metadata' => array_merge($reservation->metadata ?? [], [
                'completed_by' => $actor->id,
            ]),
        ])->save();

        return $this->settle($reservation);
    }

    public function settle(DiningReservation $reservation): DiningReservation
    {
        $settled = DB::transaction(function () use ($reservation): DiningReservation {
            /** @var DiningReservation $locked */
            $locked = DiningReservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== DiningReservation::STATUS_COMPLETED) {
                return $locked;
            }

            $total = (int) $locked->total;
            $fee = $this->percentage($total, (int) config('atutu.dining.platform_fee_bps', 0));

            if ($locked->provider_user_id !== null && $locked->provider !== null) {
                $this->wallets->recordDiningFee($fee, $locked, 'Platform fee for reservation '.$locked->reference);

                $payout = max(0, $total - $fee);

                if ($payout > 0) {
                    $this->wallets->credit(
                        $locked->provider,
                        $payout,
                        WalletTransaction::REASON_DINING_EARNING,
                        $locked,
                        'Deposit payout for reservation '.$locked->reference,
                        ['venue_id' => $locked->dining_venue_id],
                    );
                }
            } else {
                $this->wallets->recordDiningRevenue($total, $locked, 'Reservation revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            return $locked;
        });

        if ($settled->provider_user_id !== null && $settled->wasChanged('settled_at')) {
            $this->notifications->notify(
                $settled->provider_user_id,
                'dining.settled',
                'Reservation payout settled',
                'Deposit for reservation '.$settled->reference.' was credited to your wallet.',
                ['reservation_id' => $settled->id],
            );
        }

        return $settled;
    }

    public function reference(): string
    {
        return 'DIN-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
    }

    private function assertPublished(DiningVenue $venue): void
    {
        if (! $venue->isPublished()) {
            throw ValidationException::withMessages([
                'venue' => ['This restaurant is not accepting reservations.'],
            ]);
        }
    }

    private function assertSlot(DiningVenue $venue, Carbon $date, string $time, int $partySize): void
    {
        if ($partySize < 1 || $partySize > (int) config('atutu.dining.max_party', 12)) {
            throw ValidationException::withMessages([
                'party_size' => ['Party size must be between 1 and '.config('atutu.dining.max_party', 12).'.'],
            ]);
        }

        $today = now()->startOfDay();

        if ($date->lt($today)) {
            throw ValidationException::withMessages([
                'reservation_date' => ['Choose a date from today onwards.'],
            ]);
        }

        if ($date->gt($today->copy()->addDays((int) config('atutu.dining.advance_days', 60)))) {
            throw ValidationException::withMessages([
                'reservation_date' => ['Reservations open up to '.config('atutu.dining.advance_days', 60).' days ahead.'],
            ]);
        }

        if (! in_array($time, $this->slotTimes($venue), true)) {
            throw ValidationException::withMessages([
                'reservation_time' => ['Choose an available seating time.'],
            ]);
        }

        if ($date->isSameDay($today) && Carbon::parse($date->toDateString().' '.$time)->lt(now())) {
            throw ValidationException::withMessages([
                'reservation_time' => ['That seating time has already passed.'],
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function slotTimes(DiningVenue $venue): array
    {
        $window = $venue->serviceWindow();
        $step = max(15, (int) config('atutu.dining.slot_minutes', 30));
        $cursor = Carbon::parse('2000-01-01 '.$window['open']);
        $close = Carbon::parse('2000-01-01 '.$window['close']);
        $times = [];

        while ($cursor->lt($close)) {
            $times[] = $cursor->format('H:i');
            $cursor->addMinutes($step);
        }

        return $times;
    }

    private function normaliseTime(string $time): string
    {
        return Carbon::parse('2000-01-01 '.$time)->format('H:i');
    }

    private function refundBps(DiningReservation $reservation, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $freeHours = (int) config('atutu.dining.refund.free_hours', 4);
        $cutoff = $reservation->reservationDateAt()->subHours($freeHours);

        return now()->lte($cutoff)
            ? (int) config('atutu.dining.refund.refund_bps', 10000)
            : 0;
    }

    private function percentage(int $amount, int $bps): int
    {
        if ($amount <= 0 || $bps <= 0) {
            return 0;
        }

        return (int) floor($amount * min($bps, 10000) / 10000);
    }
}
