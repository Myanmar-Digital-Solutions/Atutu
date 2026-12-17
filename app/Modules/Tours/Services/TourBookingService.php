<?php

namespace App\Modules\Tours\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TourBookingService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function quote(Tour $tour, TourDeparture $departure, int $participants): array
    {
        $this->assertBookable($tour, $departure, $participants);

        $unitPrice = $departure->priceFor();
        $subtotal = $unitPrice * $participants;
        $serviceFee = $this->percentage($subtotal, (int) config('atutu.tours.service_fee_bps', 0));

        return [
            'tour_id' => $tour->id,
            'departure_id' => $departure->id,
            'participants' => $participants,
            'currency' => $tour->currency ?: config('atutu.tours.currency', 'MMK'),
            'unit_price' => $unitPrice,
            'subtotal' => $subtotal,
            'service_fee' => $serviceFee,
            'total' => $subtotal + $serviceFee,
            'starts_at' => optional($departure->starts_at)->toIso8601String(),
            'seats_remaining' => $departure->seatsRemaining(),
        ];
    }

    /**
     * @param  array{participants: int, contact_name?: ?string, contact_phone?: ?string, contact_email?: ?string, notes?: ?string}  $data
     */
    public function create(User $guest, Tour $tour, TourDeparture $departure, array $data): TourBooking
    {
        $participants = (int) $data['participants'];
        $quote = $this->quote($tour, $departure, $participants);

        $booking = DB::transaction(function () use ($guest, $tour, $departure, $data, $quote, $participants): TourBooking {
            /** @var TourDeparture $locked */
            $locked = TourDeparture::query()->whereKey($departure->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOnSale() || (int) $locked->tour_id !== (int) $tour->id) {
                throw ValidationException::withMessages([
                    'departure_id' => ['This departure is no longer on sale.'],
                ]);
            }

            if ($locked->seatsRemaining() < $participants) {
                throw ValidationException::withMessages([
                    'participants' => ['Not enough places remain on this departure.'],
                ]);
            }

            $contactName = isset($data['contact_name']) && trim((string) $data['contact_name']) !== ''
                ? trim((string) $data['contact_name'])
                : $guest->name;

            /** @var TourBooking $booking */
            $booking = TourBooking::query()->create([
                'reference' => $this->reference(),
                'user_id' => $guest->id,
                'tour_id' => $tour->id,
                'tour_departure_id' => $locked->id,
                'provider_user_id' => $tour->provider_user_id,
                'status' => TourBooking::STATUS_CONFIRMED,
                'payment_status' => TourBooking::PAYMENT_PAID,
                'participants' => $participants,
                'contact_name' => $contactName,
                'contact_phone' => $data['contact_phone'] ?? $guest->phone ?? null,
                'contact_email' => $data['contact_email'] ?? $guest->email ?? null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'subtotal' => $quote['subtotal'],
                'service_fee' => $quote['service_fee'],
                'total' => $quote['total'],
                'currency' => $quote['currency'],
                'metadata' => [
                    'tour_title' => $tour->title,
                    'city' => $tour->city,
                    'starts_at' => optional($locked->starts_at)->toIso8601String(),
                ],
            ]);

            $locked->increment('participants', $participants);

            if ($quote['total'] > 0) {
                $this->wallets->debit(
                    $guest,
                    $quote['total'],
                    WalletTransaction::REASON_TOUR_PAYMENT,
                    $booking,
                    'Tour booking '.$booking->reference,
                    ['tour_id' => $tour->id, 'departure_id' => $locked->id],
                );
            }

            return $booking;
        });

        $booking->load(['tour', 'departure']);

        $this->notifications->notify(
            $guest->id,
            'tour.booked',
            'Tour confirmed',
            $booking->tour?->title.' • '.optional($booking->departure?->starts_at)->toDayDateTimeString(),
            ['booking_id' => $booking->id, 'reference' => $booking->reference],
        );

        if ($booking->provider_user_id !== null) {
            $this->notifications->notify(
                $booking->provider_user_id,
                'tour.new_booking',
                'New tour booking',
                $booking->contact_name.' booked '.$booking->participants.' place(s) on '.$booking->tour?->title.'.',
                ['booking_id' => $booking->id],
            );
        }

        return $booking;
    }

    public function cancel(TourBooking $booking, User $actor, ?string $reason = null, bool $force = false): TourBooking
    {
        if ($booking->status === TourBooking::STATUS_CANCELLED) {
            return $booking;
        }

        $refundBps = $this->refundBps($booking, $force);

        $cancelled = DB::transaction(function () use ($booking, $actor, $reason, $refundBps): TourBooking {
            /** @var TourBooking $locked */
            $locked = TourBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === TourBooking::STATUS_CANCELLED) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            TourDeparture::query()
                ->whereKey($locked->tour_departure_id)
                ->where('participants', '>=', (int) $locked->participants)
                ->decrement('participants', (int) $locked->participants);

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->guest,
                    $refund,
                    WalletTransaction::REASON_TOUR_REFUND,
                    $locked,
                    'Refund for tour booking '.$locked->reference,
                    ['tour_id' => $locked->tour_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => TourBooking::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? TourBooking::PAYMENT_REFUNDED : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['tour', 'departure']);

        $this->notifications->notify(
            $cancelled->user_id,
            'tour.cancelled',
            'Tour booking cancelled',
            'Booking '.$cancelled->reference.' was cancelled. Refund: '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['booking_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        if ($cancelled->provider_user_id !== null) {
            $this->notifications->notify(
                $cancelled->provider_user_id,
                'tour.cancelled',
                'Tour booking cancelled',
                $cancelled->contact_name.' cancelled booking '.$cancelled->reference.'.',
                ['booking_id' => $cancelled->id],
            );
        }

        return $cancelled;
    }

    public function complete(TourBooking $booking, User $actor): TourBooking
    {
        if (! in_array($booking->status, [TourBooking::STATUS_CONFIRMED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only confirmed bookings can be completed.'],
            ]);
        }

        $booking->forceFill([
            'status' => TourBooking::STATUS_COMPLETED,
            'completed_at' => now(),
            'metadata' => array_merge($booking->metadata ?? [], [
                'completed_by' => $actor->id,
            ]),
        ])->save();

        return $this->settle($booking);
    }

    public function settle(TourBooking $booking): TourBooking
    {
        $settled = DB::transaction(function () use ($booking): TourBooking {
            /** @var TourBooking $locked */
            $locked = TourBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== TourBooking::STATUS_COMPLETED) {
                return $locked;
            }

            $total = (int) $locked->total;
            $fee = $this->percentage((int) $locked->subtotal, (int) config('atutu.tours.platform_fee_bps', 0));

            if ($locked->provider_user_id !== null && $locked->provider !== null) {
                $this->wallets->recordTourFee($fee, $locked, 'Platform fee for tour booking '.$locked->reference);

                $payout = max(0, $total - $fee);

                if ($payout > 0) {
                    $this->wallets->credit(
                        $locked->provider,
                        $payout,
                        WalletTransaction::REASON_TOUR_EARNING,
                        $locked,
                        'Tour payout for '.$locked->tour?->title,
                        ['tour_id' => $locked->tour_id],
                    );
                }
            } else {
                $this->wallets->recordTourRevenue($total, $locked, 'Tour revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            return $locked;
        });

        if ($settled->provider_user_id !== null && $settled->wasChanged('settled_at')) {
            $this->notifications->notify(
                $settled->provider_user_id,
                'tour.settled',
                'Tour payout settled',
                'Earnings for booking '.$settled->reference.' were credited to your wallet.',
                ['booking_id' => $settled->id],
            );
        }

        return $settled;
    }

    /**
     * Move a departure and, when the start time changed, tell every traveller
     * holding a seat so the meeting point is not missed.
     *
     * @param  array<string, mixed>  $data
     */
    public function reschedule(TourDeparture $departure, array $data): TourDeparture
    {
        if ($departure->status === TourDeparture::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'status' => ['A cancelled departure cannot be rescheduled.'],
            ]);
        }

        $departure->loadMissing('tour');

        $startsAt = $this->dateTime($data, 'starts_at') ?? $departure->starts_at;
        $endsAt = $this->dateTime($data, 'ends_at')
            ?? $startsAt?->copy()->addMinutes((int) ($departure->tour?->duration_minutes ?? 0));

        if ($startsAt !== null && $endsAt !== null && $endsAt->lt($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The end time must come after the start time.'],
            ]);
        }

        $capacity = isset($data['capacity']) && $data['capacity'] !== null && $data['capacity'] !== ''
            ? max(1, (int) $data['capacity'])
            : (int) $departure->capacity;

        if ($capacity < (int) $departure->participants) {
            throw ValidationException::withMessages([
                'capacity' => ['Capacity cannot fall below the '.(int) $departure->participants.' seat(s) already sold.'],
            ]);
        }

        $changed = $departure->starts_at?->ne($startsAt) || $departure->ends_at?->ne($endsAt);

        $departure->forceFill([
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'capacity' => $capacity,
            'price' => $this->money($data, 'price', $departure->price),
            'sales_start_at' => array_key_exists('sales_start_at', $data)
                ? $this->dateTime($data, 'sales_start_at')
                : $departure->sales_start_at,
            'sales_end_at' => array_key_exists('sales_end_at', $data)
                ? $this->dateTime($data, 'sales_end_at')
                : $departure->sales_end_at,
        ])->save();

        $departure->refresh()->load('tour');

        if ($changed) {
            $guests = $departure->bookings()
                ->where('status', TourBooking::STATUS_CONFIRMED)
                ->pluck('user_id')
                ->unique()
                ->values()
                ->all();

            $this->notifications->notifyMany(
                $guests,
                'tour.rescheduled',
                'Tour departure moved',
                ($departure->tour?->title ?? 'Your tour').' now starts '
                    .optional($departure->starts_at)->format('M j, Y H:i').'.',
                ['departure_id' => $departure->id],
            );
        }

        return $departure;
    }

    /**
     * @return array{bookings_cancelled: int, refund_total: int}
     */
    public function cancelDeparture(TourDeparture $departure, User $actor, ?string $reason = null): array
    {
        if ($departure->status === TourDeparture::STATUS_CANCELLED) {
            return ['bookings_cancelled' => 0, 'refund_total' => 0];
        }

        $departure->forceFill(['status' => TourDeparture::STATUS_CANCELLED])->save();

        $refundTotal = 0;
        $cancelled = 0;

        $departure->loadMissing('tour');

        foreach ($departure->bookings()->where('status', TourBooking::STATUS_CONFIRMED)->get() as $booking) {
            $refunded = $this->cancel(
                $booking,
                $actor,
                ($reason !== null && trim($reason) !== '') ? $reason : 'Departure cancelled',
                true,
            );

            $refundTotal += (int) $refunded->refund_amount;
            $cancelled++;
        }

        $departure->refresh();

        return ['bookings_cancelled' => $cancelled, 'refund_total' => $refundTotal];
    }

    public function reference(): string
    {
        return 'TRB-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dateTime(array $data, string $key): ?Carbon
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function money(array $data, string $key, ?int $fallback): ?int
    {
        if (! array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return $fallback;
        }

        return max(0, (int) $data[$key]);
    }

    private function assertBookable(Tour $tour, TourDeparture $departure, int $participants): void
    {
        if (! $tour->isPublished()) {
            throw ValidationException::withMessages([
                'tour' => ['This tour is not available for booking.'],
            ]);
        }

        if ((int) $departure->tour_id !== (int) $tour->id) {
            throw ValidationException::withMessages([
                'departure_id' => ['This departure does not belong to the selected tour.'],
            ]);
        }

        if (! $departure->isOnSale()) {
            throw ValidationException::withMessages([
                'departure_id' => ['This departure is not currently on sale.'],
            ]);
        }

        $max = min(
            (int) $tour->max_participants,
            (int) config('atutu.tours.max_per_order', 10),
        );

        if ($participants < 1 || $participants > $max) {
            throw ValidationException::withMessages([
                'participants' => ['Choose between 1 and '.$max.' participants.'],
            ]);
        }

        if ($departure->seatsRemaining() < $participants) {
            throw ValidationException::withMessages([
                'participants' => ['Only '.$departure->seatsRemaining().' place(s) remain on this departure.'],
            ]);
        }
    }

    private function refundBps(TourBooking $booking, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $startsAt = $booking->departure?->starts_at;

        if ($startsAt === null) {
            return 0;
        }

        $hours = now()->diffInHours($startsAt, false);

        if ($hours >= (int) config('atutu.tours.refund.free_hours', 72)) {
            return (int) config('atutu.tours.refund.refund_bps', 10000);
        }

        if ($hours >= (int) config('atutu.tours.refund.partial_hours', 24)) {
            return (int) config('atutu.tours.refund.partial_bps', 5000);
        }

        return 0;
    }

    private function percentage(int $amount, int $bps): int
    {
        if ($amount <= 0 || $bps <= 0) {
            return 0;
        }

        return (int) floor($amount * min($bps, 10000) / 10000);
    }
}
