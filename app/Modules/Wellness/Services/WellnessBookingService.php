<?php

namespace App\Modules\Wellness\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WellnessBookingService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return array{date: string, service_id: int, duration_minutes: int, slots: list<array{time: string, remaining: int, available: bool}>}
     */
    public function availability(WellnessService $service, Carbon $date): array
    {
        $venue = $service->venue;
        $booked = WellnessAppointment::query()
            ->where('wellness_service_id', $service->id)
            ->whereDate('appointment_date', $date->toDateString())
            ->whereIn('status', [WellnessAppointment::STATUS_CONFIRMED, WellnessAppointment::STATUS_CHECKED_IN])
            ->selectRaw('start_time, COUNT(*) as total')
            ->groupBy('start_time')
            ->pluck('total', 'start_time');

        $capacity = max(1, (int) $service->capacity);
        $slots = [];

        foreach ($this->slotTimes($venue, (int) $service->duration_minutes) as $time) {
            $count = (int) ($booked[$time] ?? 0);
            $remaining = max(0, $capacity - $count);
            $startsAt = Carbon::parse($date->toDateString().' '.$time);

            $slots[] = [
                'time' => $time,
                'remaining' => $remaining,
                'available' => $remaining > 0 && $startsAt->isFuture(),
            ];
        }

        return [
            'date' => $date->toDateString(),
            'service_id' => $service->id,
            'duration_minutes' => (int) $service->duration_minutes,
            'slots' => $slots,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quote(WellnessVenue $venue, WellnessService $service, Carbon $date, string $time): array
    {
        $this->assertBookable($venue, $service);
        $this->assertSlot($venue, $service, $date, $time);

        $price = (int) $service->price;
        $serviceFee = $this->percentage($price, (int) config('atutu.wellness.service_fee_bps', 0));

        return [
            'venue_id' => $venue->id,
            'service_id' => $service->id,
            'appointment_date' => $date->toDateString(),
            'start_time' => $time,
            'end_time' => $this->endTime($time, (int) $service->duration_minutes),
            'currency' => $venue->currency ?: config('atutu.wellness.currency', 'MMK'),
            'price' => $price,
            'service_fee' => $serviceFee,
            'total' => $price + $serviceFee,
        ];
    }

    /**
     * @param  array{appointment_date: string, start_time: string, guest_name?: ?string, guest_phone?: ?string, guest_email?: ?string, notes?: ?string}  $data
     */
    public function create(User $guest, WellnessVenue $venue, WellnessService $service, array $data): WellnessAppointment
    {
        $date = Carbon::parse($data['appointment_date'])->startOfDay();
        $time = $this->normaliseTime($data['start_time']);

        $this->assertBookable($venue, $service);
        $this->assertSlot($venue, $service, $date, $time);

        $appointment = DB::transaction(function () use ($guest, $venue, $service, $data, $date, $time): WellnessAppointment {
            /** @var WellnessService $locked */
            $locked = WellnessService::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();

            $booked = WellnessAppointment::query()
                ->where('wellness_service_id', $locked->id)
                ->whereDate('appointment_date', $date->toDateString())
                ->where('start_time', $time)
                ->whereIn('status', [WellnessAppointment::STATUS_CONFIRMED, WellnessAppointment::STATUS_CHECKED_IN])
                ->count();

            if ($booked >= max(1, (int) $locked->capacity)) {
                throw ValidationException::withMessages([
                    'start_time' => ['That time was just booked. Choose another slot.'],
                ]);
            }

            $price = (int) $locked->price;
            $serviceFee = $this->percentage($price, (int) config('atutu.wellness.service_fee_bps', 0));
            $guestName = isset($data['guest_name']) && trim((string) $data['guest_name']) !== ''
                ? trim((string) $data['guest_name'])
                : $guest->name;

            /** @var WellnessAppointment $appointment */
            $appointment = WellnessAppointment::query()->create([
                'reference' => $this->reference(),
                'user_id' => $guest->id,
                'wellness_venue_id' => $venue->id,
                'wellness_service_id' => $locked->id,
                'provider_user_id' => $venue->provider_user_id,
                'status' => WellnessAppointment::STATUS_CONFIRMED,
                'payment_status' => WellnessAppointment::PAYMENT_PAID,
                'appointment_date' => $date->toDateString(),
                'start_time' => $time,
                'end_time' => $this->endTime($time, (int) $locked->duration_minutes),
                'guest_name' => $guestName,
                'guest_phone' => $data['guest_phone'] ?? $guest->phone ?? null,
                'guest_email' => $data['guest_email'] ?? $guest->email ?? null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'price' => $price,
                'service_fee' => $serviceFee,
                'total' => $price + $serviceFee,
                'currency' => $venue->currency ?: config('atutu.wellness.currency', 'MMK'),
                'metadata' => [
                    'venue_name' => $venue->name,
                    'service_name' => $locked->name,
                    'city' => $venue->city,
                ],
            ]);

            if ($price + $serviceFee > 0) {
                $this->wallets->debit(
                    $guest,
                    $price + $serviceFee,
                    WalletTransaction::REASON_WELLNESS_PAYMENT,
                    $appointment,
                    $locked->name.' at '.$venue->name,
                    ['venue_id' => $venue->id, 'service_id' => $locked->id],
                );
            }

            return $appointment;
        });

        $appointment->load(['venue', 'service']);

        $this->notifications->notify(
            $guest->id,
            'wellness.booked',
            'Appointment confirmed',
            $appointment->service?->name.' at '.$appointment->venue?->name.' • '
                .$appointment->appointment_date->toDateString().' '.$appointment->start_time,
            ['appointment_id' => $appointment->id, 'reference' => $appointment->reference],
        );

        if ($appointment->provider_user_id !== null) {
            $this->notifications->notify(
                $appointment->provider_user_id,
                'wellness.new_appointment',
                'New appointment',
                $appointment->guest_name.' booked '.$appointment->service?->name.' on '.$appointment->appointment_date->toDateString().'.',
                ['appointment_id' => $appointment->id],
            );
        }

        return $appointment;
    }

    public function cancel(WellnessAppointment $appointment, User $actor, ?string $reason = null, bool $force = false): WellnessAppointment
    {
        if ($appointment->status === WellnessAppointment::STATUS_CANCELLED) {
            return $appointment;
        }

        $refundBps = $this->refundBps($appointment, $force);

        $cancelled = DB::transaction(function () use ($appointment, $actor, $reason, $refundBps): WellnessAppointment {
            /** @var WellnessAppointment $locked */
            $locked = WellnessAppointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === WellnessAppointment::STATUS_CANCELLED) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->guest,
                    $refund,
                    WalletTransaction::REASON_WELLNESS_REFUND,
                    $locked,
                    'Refund for appointment '.$locked->reference,
                    ['venue_id' => $locked->wellness_venue_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => WellnessAppointment::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? WellnessAppointment::PAYMENT_REFUNDED : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['venue', 'service']);

        $this->notifications->notify(
            $cancelled->user_id,
            'wellness.cancelled',
            'Appointment cancelled',
            'Appointment '.$cancelled->reference.' was cancelled. Refund: '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['appointment_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        if ($cancelled->provider_user_id !== null) {
            $this->notifications->notify(
                $cancelled->provider_user_id,
                'wellness.cancelled',
                'Appointment cancelled',
                $cancelled->guest_name.' cancelled appointment '.$cancelled->reference.'.',
                ['appointment_id' => $cancelled->id],
            );
        }

        return $cancelled;
    }

    public function checkIn(WellnessAppointment $appointment, User $actor): WellnessAppointment
    {
        if ($appointment->status !== WellnessAppointment::STATUS_CONFIRMED) {
            throw ValidationException::withMessages([
                'status' => ['Only confirmed appointments can be checked in.'],
            ]);
        }

        $appointment->forceFill([
            'status' => WellnessAppointment::STATUS_CHECKED_IN,
            'checked_in_at' => now(),
            'metadata' => array_merge($appointment->metadata ?? [], ['checked_in_by' => $actor->id]),
        ])->save();

        return $appointment;
    }

    public function complete(WellnessAppointment $appointment, User $actor): WellnessAppointment
    {
        if (! in_array($appointment->status, [WellnessAppointment::STATUS_CONFIRMED, WellnessAppointment::STATUS_CHECKED_IN], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only active appointments can be completed.'],
            ]);
        }

        $appointment->forceFill([
            'status' => WellnessAppointment::STATUS_COMPLETED,
            'checked_in_at' => $appointment->checked_in_at ?? now(),
            'completed_at' => now(),
            'metadata' => array_merge($appointment->metadata ?? [], ['completed_by' => $actor->id]),
        ])->save();

        return $this->settle($appointment);
    }

    public function settle(WellnessAppointment $appointment): WellnessAppointment
    {
        $settled = DB::transaction(function () use ($appointment): WellnessAppointment {
            /** @var WellnessAppointment $locked */
            $locked = WellnessAppointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== WellnessAppointment::STATUS_COMPLETED) {
                return $locked;
            }

            $total = (int) $locked->total;
            $fee = $this->percentage((int) $locked->price, (int) config('atutu.wellness.platform_fee_bps', 0));

            if ($locked->provider_user_id !== null && $locked->provider !== null) {
                $this->wallets->recordWellnessFee($fee, $locked, 'Platform fee for appointment '.$locked->reference);

                $payout = max(0, $total - $fee);

                if ($payout > 0) {
                    $this->wallets->credit(
                        $locked->provider,
                        $payout,
                        WalletTransaction::REASON_WELLNESS_EARNING,
                        $locked,
                        'Appointment payout for '.$locked->service?->name,
                        ['venue_id' => $locked->wellness_venue_id],
                    );
                }
            } else {
                $this->wallets->recordWellnessRevenue($total, $locked, 'Appointment revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            return $locked;
        });

        if ($settled->provider_user_id !== null && $settled->wasChanged('settled_at')) {
            $this->notifications->notify(
                $settled->provider_user_id,
                'wellness.settled',
                'Appointment payout settled',
                'Earnings for appointment '.$settled->reference.' were credited to your wallet.',
                ['appointment_id' => $settled->id],
            );
        }

        return $settled;
    }

    public function reference(): string
    {
        return 'WEL-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
    }

    private function assertBookable(WellnessVenue $venue, WellnessService $service): void
    {
        if (! $venue->isPublished()) {
            throw ValidationException::withMessages([
                'venue' => ['This venue is not accepting appointments.'],
            ]);
        }

        if ((int) $service->wellness_venue_id !== (int) $venue->id || ! $service->is_active) {
            throw ValidationException::withMessages([
                'service_id' => ['This service is not available.'],
            ]);
        }
    }

    private function assertSlot(WellnessVenue $venue, WellnessService $service, Carbon $date, string $time): void
    {
        $today = now()->startOfDay();

        if ($date->lt($today)) {
            throw ValidationException::withMessages([
                'appointment_date' => ['Choose a date from today onwards.'],
            ]);
        }

        if ($date->gt($today->copy()->addDays((int) config('atutu.wellness.advance_days', 90)))) {
            throw ValidationException::withMessages([
                'appointment_date' => ['Appointments open up to '.config('atutu.wellness.advance_days', 90).' days ahead.'],
            ]);
        }

        if (! in_array($time, $this->slotTimes($venue, (int) $service->duration_minutes), true)) {
            throw ValidationException::withMessages([
                'start_time' => ['Choose an available appointment time.'],
            ]);
        }

        if (Carbon::parse($date->toDateString().' '.$time)->isPast()) {
            throw ValidationException::withMessages([
                'start_time' => ['That appointment time has already passed.'],
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function slotTimes(?WellnessVenue $venue, int $durationMinutes): array
    {
        $open = Carbon::parse('2000-01-01 '.($venue?->open_time ?: '08:00'));
        $close = Carbon::parse('2000-01-01 '.($venue?->close_time ?: '20:00'));
        $step = max(15, (int) config('atutu.wellness.slot_minutes', 30));
        $duration = max(15, $durationMinutes);
        $cursor = $open->copy();
        $times = [];

        while ($cursor->copy()->addMinutes($duration)->lte($close)) {
            $times[] = $cursor->format('H:i');
            $cursor->addMinutes($step);
        }

        return $times;
    }

    private function endTime(string $time, int $durationMinutes): string
    {
        return Carbon::parse('2000-01-01 '.$time)->addMinutes($durationMinutes)->format('H:i');
    }

    private function normaliseTime(string $time): string
    {
        return Carbon::parse('2000-01-01 '.$time)->format('H:i');
    }

    private function refundBps(WellnessAppointment $appointment, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $cutoff = $appointment->startsAt()->subHours((int) config('atutu.wellness.refund.free_hours', 12));

        return now()->lte($cutoff)
            ? (int) config('atutu.wellness.refund.refund_bps', 10000)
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
