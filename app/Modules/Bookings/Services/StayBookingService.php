<?php

namespace App\Modules\Bookings\Services;

use App\Modules\Bookings\Models\BookingInventory;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingRoomType;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingStayReview;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StayBookingService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly PlatformEventBus $events,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{available: bool, days: list<array{date: string, remaining: int, price: int, is_closed: bool}>}
     */
    public function availability(BookingRoomType $roomType, array $data): array
    {
        [$checkIn, $checkOut, $rooms] = $this->resolveWindow($data);

        $days = [];
        $available = true;

        foreach ($this->dateRange($checkIn, $checkOut) as $date) {
            $inventory = BookingInventory::query()
                ->where('booking_room_type_id', $roomType->id)
                ->whereDate('date', $date->toDateString())
                ->first();

            $total = (int) ($inventory?->total_units ?? $roomType->total_units);
            $booked = (int) ($inventory?->booked_units ?? 0);
            $closed = (bool) ($inventory?->is_closed ?? false);
            $remaining = $closed ? 0 : max(0, $total - $booked);
            $price = (int) ($inventory?->price ?? $roomType->base_price);

            $available = $available && $remaining >= $rooms;
            $days[] = [
                'date' => $date->toDateString(),
                'remaining' => $remaining,
                'price' => $price,
                'is_closed' => $closed,
            ];
        }

        return ['available' => $available, 'days' => $days];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function quote(BookingProperty $property, BookingRoomType $roomType, array $data): array
    {
        $this->assertBookable($property, $roomType);

        [$checkIn, $checkOut, $rooms, $guests, $nights] = $this->resolveWindow($data);

        $availability = $this->availability($roomType, $data);
        $subtotal = 0;
        $nights_breakdown = [];

        foreach ($availability['days'] as $day) {
            $line = $day['price'] * $rooms;
            $subtotal += $line;
            $nights_breakdown[] = ['date' => $day['date'], 'price' => $day['price'], 'rooms' => $rooms, 'amount' => $line];
        }

        $taxes = $this->percentage($subtotal, (int) config('atutu.bookings.tax_bps', 0));
        $serviceFee = $this->percentage($subtotal, (int) config('atutu.bookings.service_fee_bps', 0));
        $platformFee = $this->percentage($subtotal, (int) config('atutu.bookings.platform_fee_bps', 0));

        return [
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'currency' => $property->currency ?: config('atutu.bookings.currency', 'MMK'),
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => $nights,
            'rooms' => $rooms,
            'guests' => $guests,
            'nightly_rate' => $nights > 0 ? intdiv($subtotal, $nights * $rooms) : 0,
            'subtotal' => $subtotal,
            'taxes' => $taxes,
            'service_fee' => $serviceFee,
            'total' => $subtotal + $taxes + $serviceFee,
            'platform_fee' => $platformFee,
            'available' => $availability['available'],
            'nights_breakdown' => $nights_breakdown,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $guest, BookingProperty $property, BookingRoomType $roomType, array $data): BookingStay
    {
        $this->assertBookable($property, $roomType);

        [$checkIn, $checkOut, $rooms, $guests, $nights] = $this->resolveWindow($data);

        $stay = DB::transaction(function () use ($guest, $property, $roomType, $data, $checkIn, $checkOut, $rooms, $guests, $nights): BookingStay {
            /** @var BookingRoomType $lockedType */
            $lockedType = BookingRoomType::query()
                ->whereKey($roomType->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedType->is_active || (int) $lockedType->booking_property_id !== (int) $property->id) {
                throw ValidationException::withMessages([
                    'booking_room_type_id' => ['This room type is not available for booking.'],
                ]);
            }

            if ($guests > (int) $lockedType->max_guests * $rooms) {
                throw ValidationException::withMessages([
                    'guests' => ['This room type cannot host the requested number of guests.'],
                ]);
            }

            $dates = $this->dateRange($checkIn, $checkOut);
            $now = now();

            BookingInventory::query()->insertOrIgnore(array_map(fn (Carbon $date): array => [
                'booking_room_type_id' => $lockedType->id,
                'date' => $date->toDateString(),
                'total_units' => $lockedType->total_units,
                'booked_units' => 0,
                'price' => null,
                'is_closed' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ], $dates));

            $inventory = BookingInventory::query()
                ->where('booking_room_type_id', $lockedType->id)
                ->whereIn('date', array_map(fn (Carbon $date): string => $date->toDateString(), $dates))
                ->orderBy('date')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (BookingInventory $row): string => $row->date->toDateString());

            $subtotal = 0;
            $nightlyRateSum = 0;

            foreach ($dates as $date) {
                $key = $date->toDateString();
                $row = $inventory->get($key);

                if ($row === null || $row->is_closed) {
                    throw ValidationException::withMessages([
                        'check_in' => ['The room is not available on '.$key.'.'],
                    ]);
                }

                $remaining = (int) $row->total_units - (int) $row->booked_units;

                if ($remaining < $rooms) {
                    throw ValidationException::withMessages([
                        'check_in' => ['Only '.max(0, $remaining).' room(s) remain on '.$key.'.'],
                    ]);
                }

                $rate = (int) ($row->price ?? $lockedType->base_price);
                $subtotal += $rate * $rooms;
                $nightlyRateSum += $rate;
            }

            $nightlyRate = $nights > 0 ? intdiv($nightlyRateSum, $nights) : 0;
            $taxes = $this->percentage($subtotal, (int) config('atutu.bookings.tax_bps', 0));
            $serviceFee = $this->percentage($subtotal, (int) config('atutu.bookings.service_fee_bps', 0));
            $total = $subtotal + $taxes + $serviceFee;

            $terms = $property->cancellationTerms();

            /** @var BookingStay $stay */
            $stay = BookingStay::query()->create([
                'reference' => $this->reference(),
                'user_id' => $guest->id,
                'booking_property_id' => $property->id,
                'booking_room_type_id' => $lockedType->id,
                'provider_user_id' => $property->provider_user_id,
                'status' => BookingStay::STATUS_CONFIRMED,
                'payment_status' => BookingStay::PAYMENT_PAID,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'nights' => $nights,
                'rooms' => $rooms,
                'guests' => $guests,
                'guest_name' => (string) ($data['guest_name'] ?? $guest->name),
                'guest_phone' => $data['guest_phone'] ?? $guest->phone ?? null,
                'guest_email' => $data['guest_email'] ?? $guest->email ?? null,
                'special_requests' => isset($data['special_requests']) && trim((string) $data['special_requests']) !== ''
                    ? trim((string) $data['special_requests'])
                    : null,
                'nightly_rate' => $nightlyRate,
                'subtotal' => $subtotal,
                'taxes' => $taxes,
                'service_fee' => $serviceFee,
                'total' => $total,
                'currency' => $property->currency ?: config('atutu.bookings.currency', 'MMK'),
                'cancellation_policy' => $property->cancellation_policy,
                'cancellation_free_hours' => $terms['free_hours'],
                'cancellation_refund_bps' => $terms['refund_bps'],
                'metadata' => [
                    'property_name' => $property->name,
                    'room_type_name' => $lockedType->name,
                    'city' => $property->city,
                ],
            ]);

            foreach ($dates as $date) {
                BookingInventory::query()
                    ->where('booking_room_type_id', $lockedType->id)
                    ->whereDate('date', $date->toDateString())
                    ->increment('booked_units', $rooms);
            }

            if ($total > 0) {
                $this->wallets->debit(
                    $guest,
                    $total,
                    WalletTransaction::REASON_STAY_PAYMENT,
                    $stay,
                    'Stay booking '.$stay->reference,
                    ['property_id' => $property->id, 'room_type_id' => $lockedType->id],
                );
            }

            return $stay;
        });

        $stay->load(['property', 'roomType', 'guest', 'provider']);

        $this->notifications->notify(
            $guest->id,
            'stay.booked',
            'Stay confirmed',
            $stay->property?->name.' • '.$stay->check_in->toDateString().' to '.$stay->check_out->toDateString(),
            ['stay_id' => $stay->id, 'reference' => $stay->reference],
        );

        if ($stay->provider_user_id !== null) {
            $this->notifications->notify(
                $stay->provider_user_id,
                'stay.new_booking',
                'New stay booking',
                $stay->guest_name.' booked '.$stay->roomType?->name.' for '.$stay->nights.' night(s).',
                ['stay_id' => $stay->id, 'reference' => $stay->reference],
            );
        }

        $this->publish($stay, 'stays.booking.confirmed', $guest);

        return $stay;
    }

    /**
     * The fact a confirmed or cancelled stay tells the platform. Trip Alerts owns
     * the journey to a property, so it reacts here instead of this app having to
     * know what an arrival reminder is.
     */
    private function publish(BookingStay $stay, string $fact, ?User $actor): void
    {
        $this->events->publish($fact, [
            'stay_id' => (int) $stay->id,
            'property_id' => (int) $stay->booking_property_id,
            'guest_id' => (int) $stay->user_id,
            'provider_id' => $stay->provider_user_id !== null ? (int) $stay->provider_user_id : null,
            'reference' => $stay->reference,
            'status' => $stay->status,
            'check_in' => optional($stay->check_in)->toIso8601String(),
            'check_out' => optional($stay->check_out)->toIso8601String(),
            'total' => (int) $stay->total,
            'currency' => $stay->currency,
        ], $actor, 'stays');
    }

    public function cancel(BookingStay $stay, User $actor, ?string $reason = null, bool $force = false): BookingStay
    {
        if (! $force && ! $stay->canBeCancelled()) {
            throw ValidationException::withMessages([
                'status' => ['This stay can no longer be cancelled.'],
            ]);
        }

        if ($stay->status === BookingStay::STATUS_CANCELLED) {
            return $stay;
        }

        $refundBps = $this->refundBps($stay, $force);

        $cancelled = DB::transaction(function () use ($stay, $actor, $reason, $refundBps): BookingStay {
            /** @var BookingStay $locked */
            $locked = BookingStay::query()->whereKey($stay->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === BookingStay::STATUS_CANCELLED) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            foreach ($this->dateRange($locked->check_in->copy(), $locked->check_out->copy()) as $date) {
                BookingInventory::query()
                    ->where('booking_room_type_id', $locked->booking_room_type_id)
                    ->whereDate('date', $date->toDateString())
                    ->where('booked_units', '>=', (int) $locked->rooms)
                    ->decrement('booked_units', (int) $locked->rooms);
            }

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->guest,
                    $refund,
                    WalletTransaction::REASON_STAY_REFUND,
                    $locked,
                    'Refund for stay '.$locked->reference,
                    ['property_id' => $locked->booking_property_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => BookingStay::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? BookingStay::PAYMENT_REFUNDED : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['property', 'roomType']);

        $this->notifications->notify(
            $cancelled->user_id,
            'stay.cancelled',
            'Stay cancelled',
            'Your stay '.$cancelled->reference.' was cancelled. Refund: '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['stay_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        if ($cancelled->provider_user_id !== null) {
            $this->notifications->notify(
                $cancelled->provider_user_id,
                'stay.cancelled',
                'Stay cancelled',
                $cancelled->guest_name.' cancelled stay '.$cancelled->reference.'.',
                ['stay_id' => $cancelled->id],
            );
        }

        $this->publish($cancelled, 'stays.booking.cancelled', $actor);

        return $cancelled;
    }

    public function checkIn(BookingStay $stay, ?User $actor = null): BookingStay
    {
        if ($stay->status !== BookingStay::STATUS_CONFIRMED) {
            throw ValidationException::withMessages([
                'status' => ['Only confirmed stays can be checked in.'],
            ]);
        }

        $stay->forceFill([
            'checked_in_at' => $stay->checked_in_at ?? now(),
            'metadata' => array_merge($stay->metadata ?? [], [
                'checked_in_by' => $actor?->id,
            ]),
        ])->save();

        return $stay;
    }

    public function checkOut(BookingStay $stay, ?User $actor = null): BookingStay
    {
        if ($stay->status !== BookingStay::STATUS_CONFIRMED) {
            throw ValidationException::withMessages([
                'status' => ['Only confirmed stays can be checked out.'],
            ]);
        }

        $stay->forceFill([
            'status' => BookingStay::STATUS_COMPLETED,
            'checked_in_at' => $stay->checked_in_at ?? now(),
            'checked_out_at' => now(),
            'metadata' => array_merge($stay->metadata ?? [], [
                'checked_out_by' => $actor?->id,
            ]),
        ])->save();

        return $stay;
    }

    public function settle(BookingStay $stay): BookingStay
    {
        $settled = DB::transaction(function () use ($stay): BookingStay {
            /** @var BookingStay $locked */
            $locked = BookingStay::query()->whereKey($stay->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== BookingStay::STATUS_COMPLETED) {
                return $locked;
            }

            $total = (int) $locked->total;
            $feeBps = (int) config('atutu.bookings.platform_fee_bps', 0);
            $fee = $this->percentage((int) $locked->subtotal, $feeBps);

            if ($locked->provider_user_id !== null) {
                $payout = max(0, $total - $fee);

                $this->wallets->recordStayFee($fee, $locked, 'Platform fee for stay '.$locked->reference);

                if ($payout > 0 && $locked->provider !== null) {
                    $this->wallets->credit(
                        $locked->provider,
                        $payout,
                        WalletTransaction::REASON_STAY_EARNING,
                        $locked,
                        'Earnings for stay '.$locked->reference,
                        ['property_id' => $locked->booking_property_id],
                    );
                }
            } else {
                $this->wallets->recordStayRevenue($total, $locked, 'Stay revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            return $locked;
        });

        if ($settled->provider_user_id !== null && $settled->wasChanged('settled_at')) {
            $this->notifications->notify(
                $settled->provider_user_id,
                'stay.settled',
                'Stay payout settled',
                'Earnings for stay '.$settled->reference.' were credited to your wallet.',
                ['stay_id' => $settled->id],
            );
        }

        return $settled;
    }

    /**
     * @param  array{rating: int, cleanliness?: ?int, location?: ?int, service?: ?int, value?: ?int, comment?: ?string}  $data
     */
    public function review(BookingStay $stay, User $user, array $data): BookingStayReview
    {
        if (! $stay->isGuest($user)) {
            throw ValidationException::withMessages([
                'stay' => ['Only the guest can review this stay.'],
            ]);
        }

        if (! in_array($stay->status, [BookingStay::STATUS_COMPLETED, BookingStay::STATUS_CONFIRMED], true)) {
            throw ValidationException::withMessages([
                'stay' => ['Only completed stays can be reviewed.'],
            ]);
        }

        if ($stay->check_out->copy()->endOfDay()->isFuture()) {
            throw ValidationException::withMessages([
                'stay' => ['You can review this stay after check-out.'],
            ]);
        }

        if ($stay->review()->exists()) {
            throw ValidationException::withMessages([
                'stay' => ['This stay has already been reviewed.'],
            ]);
        }

        $review = DB::transaction(function () use ($stay, $user, $data): BookingStayReview {
            /** @var BookingStayReview $review */
            $review = BookingStayReview::query()->create([
                'booking_stay_id' => $stay->id,
                'booking_property_id' => $stay->booking_property_id,
                'user_id' => $user->id,
                'rating' => (int) $data['rating'],
                'cleanliness' => $data['cleanliness'] ?? $data['rating'],
                'location' => $data['location'] ?? $data['rating'],
                'service' => $data['service'] ?? $data['rating'],
                'value' => $data['value'] ?? $data['rating'],
                'comment' => isset($data['comment']) && trim((string) $data['comment']) !== ''
                    ? trim((string) $data['comment'])
                    : null,
            ]);

            $stay->property?->refreshRating();

            return $review;
        });

        return $review;
    }

    public function reference(): string
    {
        return 'STY-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
    }

    private function assertBookable(BookingProperty $property, BookingRoomType $roomType): void
    {
        if (! $property->isPublished()) {
            throw ValidationException::withMessages([
                'property' => ['This property is not accepting bookings.'],
            ]);
        }

        if ((int) $roomType->booking_property_id !== (int) $property->id || ! $roomType->is_active) {
            throw ValidationException::withMessages([
                'booking_room_type_id' => ['This room type is not available.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Carbon, 1: Carbon, 2: int, 3: int, 4: int}
     */
    private function resolveWindow(array $data): array
    {
        $checkIn = Carbon::parse((string) ($data['check_in'] ?? ''))->startOfDay();
        $checkOut = Carbon::parse((string) ($data['check_out'] ?? ''))->startOfDay();
        $rooms = max(1, (int) ($data['rooms'] ?? 1));
        $guests = max(1, (int) ($data['guests'] ?? 1));

        if ($checkOut->lte($checkIn)) {
            throw ValidationException::withMessages([
                'check_out' => ['Check-out must be after check-in.'],
            ]);
        }

        if ($checkIn->isPast()) {
            throw ValidationException::withMessages([
                'check_in' => ['Check-in cannot be in the past.'],
            ]);
        }

        $nights = (int) $checkIn->diffInDays($checkOut);

        if ($nights > (int) config('atutu.bookings.max_nights', 30)) {
            throw ValidationException::withMessages([
                'check_out' => ['Stays cannot exceed '.config('atutu.bookings.max_nights', 30).' nights.'],
            ]);
        }

        if ($rooms > (int) config('atutu.bookings.max_rooms', 5)) {
            throw ValidationException::withMessages([
                'rooms' => ['You can book at most '.config('atutu.bookings.max_rooms', 5).' rooms per stay.'],
            ]);
        }

        if ($guests > (int) config('atutu.bookings.max_guests', 20)) {
            throw ValidationException::withMessages([
                'guests' => ['You can book for at most '.config('atutu.bookings.max_guests', 20).' guests per stay.'],
            ]);
        }

        $advanceDays = (int) config('atutu.bookings.advance_days', 365);

        if ($checkIn->gt(now()->addDays($advanceDays))) {
            throw ValidationException::withMessages([
                'check_in' => ['Bookings can only be made up to '.$advanceDays.' days in advance.'],
            ]);
        }

        return [$checkIn, $checkOut, $rooms, $guests, $nights];
    }

    /**
     * @return list<Carbon>
     */
    private function dateRange(Carbon $checkIn, Carbon $checkOut): array
    {
        $dates = [];

        for ($date = $checkIn->copy(); $date->lt($checkOut); $date->addDay()) {
            $dates[] = $date->copy();
        }

        return $dates;
    }

    private function refundBps(BookingStay $stay, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $deadline = $stay->check_in->copy()->startOfDay()->subHours((int) $stay->cancellation_free_hours);

        return now()->lte($deadline) ? (int) $stay->cancellation_refund_bps : 0;
    }

    private function percentage(int $amount, int $bps): int
    {
        return (int) round($amount * $bps / 10000);
    }
}
