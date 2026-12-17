<?php

namespace App\Modules\Cinema\Services;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaShowtimeSeat;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Cinema\Models\CinemaWaitlistEntry;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CinemaTicketingService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function quote(CinemaShowtime $showtime, int $quantity): array
    {
        $this->assertOnSale($showtime);

        $quantity = max(1, $quantity);
        $max = (int) config('atutu.cinema.max_per_order', 8);

        if ($quantity > $max) {
            throw ValidationException::withMessages([
                'quantity' => ['You can buy at most '.$max.' tickets per order.'],
            ]);
        }

        $available = $showtime->hasSeatSelection()
            ? $showtime->seatsAvailable()
            : $showtime->seatsRemaining();

        if ($available < $quantity) {
            throw ValidationException::withMessages([
                'quantity' => ['Only '.$available.' seat(s) remain for this showtime.'],
            ]);
        }

        $subtotal = (int) $showtime->base_price * $quantity;
        $serviceFee = $this->percentage($subtotal, (int) config('atutu.cinema.service_fee_bps', 0));

        return [
            'showtime_id' => $showtime->id,
            'movie_id' => $showtime->cinema_movie_id,
            'quantity' => $quantity,
            'currency' => $showtime->currency ?: config('atutu.cinema.currency', 'MMK'),
            'unit_price' => (int) $showtime->base_price,
            'subtotal' => $subtotal,
            'service_fee' => $serviceFee,
            'total' => $subtotal + $serviceFee,
            'seat_selection_required' => $showtime->hasSeatSelection(),
            'seats_available' => $available,
            'seat_layout' => $showtime->seat_layout,
        ];
    }

    /**
     * @param  array{quantity: int, seats?: list<string>, attendees?: list<array{name?: ?string, email?: ?string, seat?: ?string}>, attendee_name?: ?string, attendee_email?: ?string}  $data
     */
    public function purchase(User $buyer, CinemaShowtime $showtime, array $data): CinemaOrder
    {
        $quantity = (int) ($data['quantity'] ?? 0);
        $quote = $this->quote($showtime, $quantity);
        $selectedSeats = $this->normaliseSeats($data['seats'] ?? []);

        if ($showtime->hasSeatSelection()) {
            if ($selectedSeats->count() !== $quote['quantity']) {
                throw ValidationException::withMessages([
                    'seats' => ['Choose exactly '.$quote['quantity'].' seat(s) for this showtime.'],
                ]);
            }

            if ($selectedSeats->unique()->count() !== $selectedSeats->count()) {
                throw ValidationException::withMessages([
                    'seats' => ['Each seat can only be selected once.'],
                ]);
            }
        }

        $points = 0;

        $order = DB::transaction(function () use ($buyer, $showtime, $data, $quote, $selectedSeats): CinemaOrder {
            /** @var CinemaShowtime $locked */
            $locked = CinemaShowtime::query()->whereKey($showtime->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOnSale()) {
                throw ValidationException::withMessages([
                    'showtime' => ['This showtime is no longer on sale.'],
                ]);
            }

            $available = $locked->hasSeatSelection()
                ? $locked->seatsAvailable()
                : $locked->seatsRemaining();

            if ($available < $quote['quantity']) {
                throw ValidationException::withMessages([
                    'quantity' => ['Not enough seats remain for this showtime.'],
                ]);
            }

            /** @var Collection<int, CinemaShowtimeSeat> $seatModels */
            $seatModels = collect();

            if ($locked->hasSeatSelection()) {
                $seatModels = CinemaShowtimeSeat::query()
                    ->where('cinema_showtime_id', $locked->id)
                    ->whereIn('seat_code', $selectedSeats->all())
                    ->orderBy('row_label')
                    ->orderBy('seat_number')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('seat_code');

                if ($seatModels->count() !== $selectedSeats->count()) {
                    throw ValidationException::withMessages([
                        'seats' => ['One or more of the selected seats do not belong to this showtime.'],
                    ]);
                }

                foreach ($selectedSeats as $code) {
                    $seat = $seatModels->get($code);

                    if ($seat === null || $seat->status !== CinemaShowtimeSeat::STATUS_AVAILABLE) {
                        throw ValidationException::withMessages([
                            'seats' => ['Seat '.$code.' is no longer available.'],
                        ]);
                    }
                }
            }

            /** @var CinemaOrder $order */
            $order = CinemaOrder::query()->create([
                'reference' => $this->reference(),
                'user_id' => $buyer->id,
                'cinema_showtime_id' => $locked->id,
                'status' => CinemaOrder::STATUS_PAID,
                'payment_status' => 'paid',
                'subtotal' => $quote['subtotal'],
                'service_fee' => $quote['service_fee'],
                'total' => $quote['total'],
                'currency' => $quote['currency'],
                'metadata' => [
                    'movie_title' => $locked->movie?->title,
                    'venue_name' => $locked->venue?->name,
                    'screen_name' => $locked->screen_name,
                    'starts_at' => $locked->starts_at?->toIso8601String(),
                    'seats' => $selectedSeats->all(),
                ],
            ]);

            $attendees = collect($data['attendees'] ?? [])->values();
            $defaultName = isset($data['attendee_name']) && trim((string) $data['attendee_name']) !== ''
                ? trim((string) $data['attendee_name'])
                : $buyer->name;
            $defaultEmail = $data['attendee_email'] ?? $buyer->email ?? null;
            $seatList = $seatModels->values();
            $genericLabels = $locked->hasSeatSelection() ? collect() : $this->genericSeatLabels($data, $selectedSeats, $quote['quantity']);

            if (! $locked->hasSeatSelection()) {
                $this->assertGenericSeatsAvailable($locked, $genericLabels);
            }

            for ($i = 0; $i < $quote['quantity']; $i++) {
                $attendee = $attendees->get($i, []);
                $name = isset($attendee['name']) && trim((string) $attendee['name']) !== ''
                    ? trim((string) $attendee['name'])
                    : $defaultName;
                $email = isset($attendee['email']) && trim((string) $attendee['email']) !== ''
                    ? trim((string) $attendee['email'])
                    : $defaultEmail;

                /** @var CinemaShowtimeSeat|null $seat */
                $seat = $seatList->get($i);
                $seatLabel = $seat?->seat_code ?? (string) ($genericLabels->get($i) ?: 'GA');

                /** @var CinemaTicket $ticket */
                $ticket = CinemaTicket::query()->create([
                    'cinema_order_id' => $order->id,
                    'cinema_showtime_id' => $locked->id,
                    'cinema_movie_id' => $locked->cinema_movie_id,
                    'user_id' => $buyer->id,
                    'code' => $this->ticketCode(),
                    'cinema_seat_id' => $seat?->id,
                    'seat' => $seatLabel,
                    'seat_row' => $seat?->row_label,
                    'seat_number' => $seat?->seat_number,
                    'attendee_name' => mb_substr((string) $name, 0, 120),
                    'attendee_email' => $email,
                    'status' => CinemaTicket::STATUS_VALID,
                    'issued_at' => now(),
                ]);

                if ($seat !== null) {
                    $seat->forceFill([
                        'status' => CinemaShowtimeSeat::STATUS_SOLD,
                        'cinema_ticket_id' => $ticket->id,
                    ])->save();
                }
            }

            $locked->increment('seats_sold', $quote['quantity']);

            CinemaWaitlistEntry::query()
                ->where('cinema_showtime_id', $locked->id)
                ->where('user_id', $buyer->id)
                ->whereIn('status', [CinemaWaitlistEntry::STATUS_WAITING, CinemaWaitlistEntry::STATUS_NOTIFIED])
                ->update([
                    'status' => CinemaWaitlistEntry::STATUS_CONVERTED,
                    'converted_at' => now(),
                ]);

            if ($quote['total'] > 0) {
                $this->wallets->debit(
                    $buyer,
                    $quote['total'],
                    WalletTransaction::REASON_CINEMA_PAYMENT,
                    $order,
                    'Cinema tickets for '.($locked->movie?->title ?? 'showtime'),
                    ['showtime_id' => $locked->id, 'quantity' => $quote['quantity'], 'seats' => $selectedSeats->all()],
                );
            }

            return $order;
        });

        $order->load(['showtime.movie', 'showtime.venue', 'tickets']);

        $points = $this->awardLoyalty($order, $buyer);

        try {
            $this->tripAlerts->trackCinemaOrder($order);
        } catch (\Throwable $exception) {
            Log::warning('Cinema trip alert failed', ['order_id' => $order->id, 'error' => $exception->getMessage()]);
        }

        $body = $order->tickets->count().' ticket(s) for '.$order->showtime?->movie?->title.'. Ref '.$order->reference.'.';

        if ($points > 0) {
            $body .= ' '.number_format($points).' reward points were added.';
        }

        $this->notifications->notify(
            $buyer->id,
            'cinema.purchased',
            'Cinema tickets confirmed',
            $body,
            ['order_id' => $order->id, 'reference' => $order->reference, 'points' => $points],
        );

        return $order;
    }

    public function cancel(CinemaOrder $order, User $actor, ?string $reason = null, bool $force = false): CinemaOrder
    {
        if (in_array($order->status, [CinemaOrder::STATUS_CANCELLED, CinemaOrder::STATUS_REFUNDED], true)) {
            return $order;
        }

        $refundBps = $this->refundBps($order, $force);
        $released = 0;

        $cancelled = DB::transaction(function () use ($order, $actor, $reason, $refundBps, &$released): CinemaOrder {
            /** @var CinemaOrder $locked */
            $locked = CinemaOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [CinemaOrder::STATUS_CANCELLED, CinemaOrder::STATUS_REFUNDED], true)) {
                return $locked;
            }

            $refund = $this->percentage((int) $locked->total, $refundBps);

            $activeTickets = $locked->tickets()
                ->whereIn('status', [CinemaTicket::STATUS_VALID, CinemaTicket::STATUS_USED])
                ->get();

            $released = $activeTickets->count();

            $this->releaseSeats($activeTickets);

            $locked->tickets()
                ->whereIn('status', [CinemaTicket::STATUS_VALID, CinemaTicket::STATUS_USED])
                ->update([
                    'status' => CinemaTicket::STATUS_REFUNDED,
                    'cinema_seat_id' => null,
                ]);

            CinemaShowtime::query()
                ->whereKey($locked->cinema_showtime_id)
                ->where('seats_sold', '>=', $released)
                ->decrement('seats_sold', $released);

            if ($refund > 0) {
                $this->wallets->credit(
                    $locked->buyer,
                    $refund,
                    WalletTransaction::REASON_CINEMA_REFUND,
                    $locked,
                    'Refund for cinema order '.$locked->reference,
                    ['showtime_id' => $locked->cinema_showtime_id, 'refund_bps' => $refundBps],
                );
            }

            $locked->forceFill([
                'status' => $refund > 0 ? CinemaOrder::STATUS_REFUNDED : CinemaOrder::STATUS_CANCELLED,
                'payment_status' => $refund > 0 ? 'refunded' : $locked->payment_status,
                'refund_amount' => $refund,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ])->save();

            return $locked;
        });

        $cancelled->load(['showtime.movie', 'showtime.venue']);

        if ($released > 0 && $cancelled->showtime !== null && $cancelled->showtime->status === CinemaShowtime::STATUS_SCHEDULED) {
            $this->notifyWaitlist($cancelled->showtime, $released);
        }

        $this->notifications->notify(
            $cancelled->user_id,
            'cinema.cancelled',
            'Cinema order cancelled',
            'Order '.$cancelled->reference.' was cancelled. Refund: '
                .Money::format((int) $cancelled->refund_amount, $cancelled->currency).'.',
            ['order_id' => $cancelled->id, 'refund_amount' => (int) $cancelled->refund_amount],
        );

        $this->tripAlerts->cancelForSource(TripAlert::SOURCE_CINEMA_ORDER, (int) $cancelled->id);

        return $cancelled;
    }

    public function checkIn(CinemaShowtime $showtime, string $code, User $actor): CinemaTicket
    {
        $code = strtoupper(trim($code));

        /** @var CinemaTicket|null $ticket */
        $ticket = CinemaTicket::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('code', $code)
            ->first();

        if ($ticket === null) {
            throw ValidationException::withMessages([
                'code' => ['Ticket not found for this showtime.'],
            ]);
        }

        if ($ticket->status === CinemaTicket::STATUS_USED) {
            throw ValidationException::withMessages([
                'code' => ['This ticket was already checked in.'],
            ]);
        }

        if ($ticket->status !== CinemaTicket::STATUS_VALID) {
            throw ValidationException::withMessages([
                'code' => ['This ticket is not valid for entry.'],
            ]);
        }

        if ($showtime->status === CinemaShowtime::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'code' => ['This showtime was cancelled.'],
            ]);
        }

        $ticket->forceFill([
            'status' => CinemaTicket::STATUS_USED,
            'checked_in_at' => now(),
            'checked_in_by' => $actor->id,
        ])->save();

        return $ticket;
    }

    /**
     * @return array{layout: array<string, mixed>|null, seats: list<array<string, mixed>>, seats_available: int, seat_selection_required: bool}
     */
    public function seatMap(CinemaShowtime $showtime): array
    {
        $showtime->loadMissing(['movie', 'venue']);

        if (! $showtime->hasSeatSelection()) {
            return [
                'layout' => null,
                'seats' => [],
                'seats_available' => $showtime->seatsRemaining(),
                'seat_selection_required' => false,
            ];
        }

        $seats = $showtime->seats()
            ->orderBy('row_label')
            ->orderBy('seat_number')
            ->get()
            ->map(fn (CinemaShowtimeSeat $seat): array => [
                'code' => $seat->seat_code,
                'row' => $seat->row_label,
                'number' => (int) $seat->seat_number,
                'status' => $seat->status,
                'available' => $seat->status === CinemaShowtimeSeat::STATUS_AVAILABLE,
            ])
            ->all();

        return [
            'layout' => $showtime->seat_layout,
            'seats' => $seats,
            'seats_available' => $showtime->seatsAvailable(),
            'seat_selection_required' => true,
        ];
    }

    public function joinWaitlist(User $user, CinemaShowtime $showtime, int $quantity = 1): CinemaWaitlistEntry
    {
        $max = (int) config('atutu.cinema.max_per_order', 8);
        $quantity = max(1, min($max, $quantity));

        if ($showtime->status !== CinemaShowtime::STATUS_SCHEDULED || $showtime->starts_at === null || $showtime->starts_at->isPast()) {
            throw ValidationException::withMessages([
                'showtime' => ['This showtime is no longer open for a waitlist.'],
            ]);
        }

        if (! $showtime->isSoldOut()) {
            throw ValidationException::withMessages([
                'showtime' => ['Seats are available for this showtime. Book now instead of joining the waitlist.'],
            ]);
        }

        /** @var CinemaWaitlistEntry $entry */
        $entry = CinemaWaitlistEntry::query()->updateOrCreate(
            ['cinema_showtime_id' => $showtime->id, 'user_id' => $user->id],
            [
                'quantity' => $quantity,
                'status' => CinemaWaitlistEntry::STATUS_WAITING,
                'notified_at' => null,
                'converted_at' => null,
            ],
        );

        return $entry;
    }

    public function leaveWaitlist(User $user, CinemaShowtime $showtime): bool
    {
        $updated = CinemaWaitlistEntry::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('user_id', $user->id)
            ->whereIn('status', [CinemaWaitlistEntry::STATUS_WAITING, CinemaWaitlistEntry::STATUS_NOTIFIED])
            ->update(['status' => CinemaWaitlistEntry::STATUS_CANCELLED]);

        return $updated > 0;
    }

    /**
     * @param  array{cinema_venue_id: int, cinema_movie_id: int, screen_name: string, starts_at: string, ends_at?: ?string, base_price: int, total_seats?: ?int, seat_rows?: ?int, seats_per_row?: ?int, aisle_after?: ?int, sales_start_at?: ?string, sales_end_at?: ?string}  $data
     */
    public function createShowtime(array $data, ?User $actor = null): CinemaShowtime
    {
        $venue = CinemaVenue::query()->findOrFail($data['cinema_venue_id']);
        $movie = CinemaMovie::query()->findOrFail($data['cinema_movie_id']);

        $startsAt = Carbon::parse($data['starts_at']);
        $endsAt = isset($data['ends_at']) && $data['ends_at'] !== null
            ? Carbon::parse($data['ends_at'])
            : $startsAt->copy()->addMinutes((int) $movie->duration_minutes + 15);

        $this->assertNoScheduleConflict($venue->id, $data['screen_name'], $startsAt, $endsAt);

        $rows = max(0, (int) ($data['seat_rows'] ?? 0));
        $perRow = max(0, (int) ($data['seats_per_row'] ?? 0));
        $totalSeats = $rows > 0 && $perRow > 0
            ? $rows * $perRow
            : max(1, (int) ($data['total_seats'] ?? 100));

        /** @var CinemaShowtime $showtime */
        $showtime = CinemaShowtime::query()->create([
            'cinema_venue_id' => $venue->id,
            'cinema_movie_id' => $movie->id,
            'screen_name' => $data['screen_name'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'base_price' => max(0, (int) $data['base_price']),
            'currency' => (string) ($venue->currency ?: config('atutu.cinema.currency', 'MMK')),
            'total_seats' => $totalSeats,
            'seats_sold' => 0,
            'status' => CinemaShowtime::STATUS_SCHEDULED,
            'sales_start_at' => isset($data['sales_start_at']) ? Carbon::parse($data['sales_start_at']) : null,
            'sales_end_at' => isset($data['sales_end_at']) ? Carbon::parse($data['sales_end_at']) : null,
        ]);

        if ($rows > 0 && $perRow > 0) {
            $this->generateSeats($showtime, $rows, $perRow, max(0, (int) ($data['aisle_after'] ?? 0)));
        }

        return $showtime->refresh()->load(['movie', 'venue']);
    }

    /**
     * @param  array{starts_at?: ?string, ends_at?: ?string, screen_name?: ?string, base_price?: ?int}  $data
     */
    public function rescheduleShowtime(CinemaShowtime $showtime, array $data, User $actor): CinemaShowtime
    {
        if ($showtime->status === CinemaShowtime::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'showtime' => ['A cancelled showtime cannot be rescheduled.'],
            ]);
        }

        $showtime->loadMissing('movie');
        $startsAt = isset($data['starts_at']) && $data['starts_at'] !== null
            ? Carbon::parse($data['starts_at'])
            : $showtime->starts_at;
        $endsAt = isset($data['ends_at']) && $data['ends_at'] !== null
            ? Carbon::parse($data['ends_at'])
            : $startsAt->copy()->addMinutes((int) ($showtime->movie?->duration_minutes ?? 120) + 15);
        $screen = (string) ($data['screen_name'] ?? $showtime->screen_name);

        $this->assertNoScheduleConflict($showtime->cinema_venue_id, $screen, $startsAt, $endsAt, $showtime->id);

        $showtime->forceFill([
            'screen_name' => $screen,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'base_price' => isset($data['base_price']) ? max(0, (int) $data['base_price']) : $showtime->base_price,
        ])->save();

        $showtime = $showtime->refresh()->load(['movie', 'venue']);

        $buyers = $showtime->orders()
            ->where('status', CinemaOrder::STATUS_PAID)
            ->pluck('user_id')
            ->unique()
            ->values();

        if ($buyers->isNotEmpty()) {
            $this->notifications->notifyMany(
                $buyers->all(),
                'cinema.rescheduled',
                'Cinema showtime moved',
                $showtime->movie?->title.' now starts '.$showtime->starts_at?->format('M j, Y H:i').' on '.$showtime->screen_name.'.',
                ['showtime_id' => $showtime->id],
            );
        }

        return $showtime;
    }

    /**
     * @return array{orders_cancelled: int, tickets_refunded: int, refund_total: int}
     */
    public function cancelShowtime(CinemaShowtime $showtime, User $actor, ?string $reason = null): array
    {
        if ($showtime->status === CinemaShowtime::STATUS_CANCELLED) {
            return ['orders_cancelled' => 0, 'tickets_refunded' => 0, 'refund_total' => 0];
        }

        $showtime->forceFill([
            'status' => CinemaShowtime::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $actor->id,
            'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
        ])->save();

        $orders = $showtime->orders()
            ->where('status', CinemaOrder::STATUS_PAID)
            ->get();

        $ordersCancelled = 0;
        $ticketsRefunded = 0;
        $refundTotal = 0;

        foreach ($orders as $order) {
            $ticketsRefunded += (int) $order->tickets()->count();
            $cancelled = $this->cancel($order, $actor, $reason ?? 'Showtime cancelled', true);
            $refundTotal += (int) $cancelled->refund_amount;
            $ordersCancelled++;
        }

        // One bulk write for the waitlist, matching the reschedule path above: a
        // cancelled screening closes every entry with the same sentence, and the
        // old per-entry loop cost two queries each inside the admin request.
        $waitlist = CinemaWaitlistEntry::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->whereIn('status', [CinemaWaitlistEntry::STATUS_WAITING, CinemaWaitlistEntry::STATUS_NOTIFIED])
            ->get(['id', 'user_id']);

        if ($waitlist->isNotEmpty()) {
            CinemaWaitlistEntry::query()
                ->whereIn('id', $waitlist->pluck('id')->all())
                ->update(['status' => CinemaWaitlistEntry::STATUS_CANCELLED]);

            $this->notifications->notifyMany(
                $waitlist->pluck('user_id')->map(static fn ($id) => (int) $id)->all(),
                'cinema.waitlist_cancelled',
                'Cinema showtime cancelled',
                'The showtime for '.($showtime->movie?->title ?? 'your movie').' was cancelled. The waitlist is closed.',
                ['showtime_id' => $showtime->id],
            );
        }

        return [
            'orders_cancelled' => $ordersCancelled,
            'tickets_refunded' => $ticketsRefunded,
            'refund_total' => $refundTotal,
        ];
    }

    public function settleShowtime(CinemaShowtime $showtime): int
    {
        if ($showtime->status === CinemaShowtime::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'showtime' => ['A cancelled showtime cannot be settled.'],
            ]);
        }

        $count = 0;

        $showtime->orders()
            ->where('status', CinemaOrder::STATUS_PAID)
            ->whereNull('settled_at')
            ->each(function (CinemaOrder $order) use (&$count): void {
                $this->settleOrder($order);
                $count++;
            });

        CinemaShowtime::query()
            ->whereKey($showtime->id)
            ->whereNull('settled_at')
            ->update(['settled_at' => now(), 'status' => CinemaShowtime::STATUS_SETTLED]);

        if ($showtime->venue?->provider_user_id !== null && $count > 0) {
            $this->notifications->notify(
                $showtime->venue->provider_user_id,
                'cinema.settled',
                'Cinema payouts settled',
                $count.' order(s) for '.$showtime->movie?->title.' were settled to your wallet.',
                ['showtime_id' => $showtime->id],
            );
        }

        return $count;
    }

    public function settleOrder(CinemaOrder $order): CinemaOrder
    {
        return DB::transaction(function () use ($order): CinemaOrder {
            /** @var CinemaOrder $locked */
            $locked = CinemaOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->settled_at !== null || $locked->status !== CinemaOrder::STATUS_PAID) {
                return $locked;
            }

            $showtime = $locked->showtime;

            if ($showtime === null || $showtime->status === CinemaShowtime::STATUS_CANCELLED || ! $showtime->hasEnded()) {
                return $locked;
            }

            $total = (int) $locked->total;
            $fee = $this->percentage((int) $locked->subtotal, (int) config('atutu.cinema.platform_fee_bps', 0));
            $provider = $showtime->venue?->provider;

            if ($provider !== null) {
                $this->wallets->recordCinemaFee($fee, $locked, 'Platform fee for cinema order '.$locked->reference);

                $payout = max(0, $total - $fee);

                if ($payout > 0) {
                    $this->wallets->credit(
                        $provider,
                        $payout,
                        WalletTransaction::REASON_CINEMA_EARNING,
                        $locked,
                        'Cinema sales payout for '.($showtime->movie?->title ?? 'showtime'),
                        ['showtime_id' => $showtime->id],
                    );
                }
            } else {
                $this->wallets->recordCinemaRevenue($total, $locked, 'Cinema revenue '.$locked->reference);
            }

            $locked->forceFill(['settled_at' => now()])->save();

            return $locked;
        });
    }

    public function reference(): string
    {
        do {
            $reference = 'CIN-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (CinemaOrder::query()->where('reference', $reference)->exists());

        return $reference;
    }

    public function ticketCode(): string
    {
        do {
            $code = 'CT'.strtoupper(Str::random(18));
        } while (CinemaTicket::query()->where('code', $code)->exists());

        return $code;
    }

    public function generateSeats(CinemaShowtime $showtime, int $rows, int $seatsPerRow, int $aisleAfter = 0): int
    {
        $rows = max(1, min(26 * 2, $rows));
        $seatsPerRow = max(1, min(60, $seatsPerRow));
        $now = now();
        $records = [];

        for ($row = 0; $row < $rows; $row++) {
            $label = $this->rowLabel($row);

            for ($number = 1; $number <= $seatsPerRow; $number++) {
                $records[] = [
                    'cinema_showtime_id' => $showtime->id,
                    'seat_code' => $label.$number,
                    'row_label' => $label,
                    'seat_number' => $number,
                    'status' => CinemaShowtimeSeat::STATUS_AVAILABLE,
                    'cinema_ticket_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($records, 500) as $chunk) {
            CinemaShowtimeSeat::query()->insert($chunk);
        }

        $showtime->forceFill([
            'total_seats' => $rows * $seatsPerRow,
            'seat_layout' => [
                'rows' => $rows,
                'seats_per_row' => $seatsPerRow,
                'aisle_after' => max(0, min($seatsPerRow, $aisleAfter)),
                'row_labels' => array_map(fn (int $index): string => $this->rowLabel($index), range(0, $rows - 1)),
            ],
        ])->save();

        return $rows * $seatsPerRow;
    }

    private function notifyWaitlist(CinemaShowtime $showtime, int $released): int
    {
        if ($released <= 0) {
            return 0;
        }

        $showtime->refresh();
        $available = $showtime->seatsAvailable();

        if ($available <= 0) {
            return 0;
        }

        $invited = collect();
        $seatsLeft = $available;

        $entries = CinemaWaitlistEntry::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->where('status', CinemaWaitlistEntry::STATUS_WAITING)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($entries as $entry) {
            if ($seatsLeft <= 0) {
                break;
            }

            $invited->push($entry);
            $seatsLeft -= max(1, (int) $entry->quantity);
        }

        if ($invited->isEmpty()) {
            return 0;
        }

        // The seats run out per entry, but the invitation is one sentence, so it is
        // written once: this runs while cancelling an order, not in a queue.
        CinemaWaitlistEntry::query()
            ->whereIn('id', $invited->pluck('id')->all())
            ->update([
                'status' => CinemaWaitlistEntry::STATUS_NOTIFIED,
                'notified_at' => now(),
            ]);

        $this->notifications->notifyMany(
            $invited->map(static fn (CinemaWaitlistEntry $entry): int => (int) $entry->user_id)->all(),
            'cinema.waitlist_open',
            'Seats opened up',
            'Seats are available for '.($showtime->movie?->title ?? 'your movie').' at '
                .$showtime->starts_at?->format('M j, H:i').'. Book before they sell out.',
            ['showtime_id' => $showtime->id],
        );

        return $invited->count();
    }

    /**
     * @param  Collection<int, CinemaTicket>  $tickets
     */
    private function releaseSeats(Collection $tickets): void
    {
        $seatIds = $tickets->pluck('cinema_seat_id')->filter()->all();

        if ($seatIds === []) {
            return;
        }

        CinemaShowtimeSeat::query()
            ->whereIn('id', $seatIds)
            ->update([
                'status' => CinemaShowtimeSeat::STATUS_AVAILABLE,
                'cinema_ticket_id' => null,
            ]);
    }

    /**
     * @param  list<string>|array<int, string>  $seats
     * @return Collection<int, string>
     */
    private function normaliseSeats(array $seats): Collection
    {
        return collect($seats)
            ->map(fn ($seat): string => mb_strtoupper(trim((string) $seat)))
            ->filter(fn (string $seat): bool => $seat !== '')
            ->unique()
            ->values();
    }

    /**
     * @param  array{attendees?: list<array{seat?: ?string}>, seats?: list<string>}  $data
     * @param  Collection<int, string>  $selectedSeats
     * @return Collection<int, string>
     */
    private function genericSeatLabels(array $data, Collection $selectedSeats, int $quantity): Collection
    {
        $attendees = collect($data['attendees'] ?? [])->values();
        $labels = collect();

        for ($i = 0; $i < $quantity; $i++) {
            $label = $selectedSeats->get($i);
            $attendeeSeat = $attendees->get($i, [])['seat'] ?? null;

            if (($label === null || $label === '') && is_string($attendeeSeat)) {
                $label = mb_strtoupper(trim($attendeeSeat));
            }

            $labels->push($label !== null && $label !== '' ? mb_substr($label, 0, 40) : 'GA');
        }

        return $labels;
    }

    /**
     * @param  Collection<int, string>  $labels
     */
    private function assertGenericSeatsAvailable(CinemaShowtime $showtime, Collection $labels): void
    {
        $assigned = $labels->filter(fn (string $label): bool => $label !== '' && $label !== 'GA')->values();

        if ($assigned->isEmpty()) {
            return;
        }

        if ($assigned->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages([
                'seats' => ['Each seat can only be selected once.'],
            ]);
        }

        $taken = CinemaTicket::query()
            ->where('cinema_showtime_id', $showtime->id)
            ->whereIn('status', [CinemaTicket::STATUS_VALID, CinemaTicket::STATUS_USED])
            ->whereIn('seat', $assigned->all())
            ->pluck('seat')
            ->map(fn ($seat): string => mb_strtoupper((string) $seat))
            ->all();

        if ($taken !== []) {
            throw ValidationException::withMessages([
                'seats' => ['Seat '.implode(', ', array_unique($taken)).' is already taken for this showtime.'],
            ]);
        }
    }

    private function awardLoyalty(CinemaOrder $order, User $buyer): int
    {
        try {
            $transaction = $this->loyalty->awardSpend(
                $buyer,
                (int) $order->total,
                LoyaltyTransaction::SOURCE_CINEMA_TICKETS,
                (int) $order->id,
                'Cinema tickets '.$order->reference,
            );

            return (int) ($transaction?->points ?? 0);
        } catch (\Throwable $exception) {
            Log::warning('Cinema loyalty award failed', ['order_id' => $order->id, 'error' => $exception->getMessage()]);

            return 0;
        }
    }

    private function assertOnSale(CinemaShowtime $showtime): void
    {
        $movie = $showtime->movie;

        if ($movie !== null && ! $movie->isPublished()) {
            throw ValidationException::withMessages([
                'showtime' => ['This movie is not available for booking.'],
            ]);
        }

        if (! $showtime->isOnSale()) {
            throw ValidationException::withMessages([
                'showtime' => ['This showtime is not currently on sale.'],
            ]);
        }
    }

    private function assertNoScheduleConflict(
        int $venueId,
        string $screen,
        Carbon $startsAt,
        Carbon $endsAt,
        ?int $ignoreId = null,
    ): void {
        $conflict = CinemaShowtime::query()
            ->where('cinema_venue_id', $venueId)
            ->where('screen_name', $screen)
            ->where('status', CinemaShowtime::STATUS_SCHEDULED)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('starts_at', '<', $endsAt)
            ->where(function ($query) use ($startsAt): void {
                $query->where('ends_at', '>', $startsAt)->orWhereNull('ends_at');
            })
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'starts_at' => ['Another showtime is already scheduled on this screen during that time.'],
            ]);
        }
    }

    private function refundBps(CinemaOrder $order, bool $force): int
    {
        if ($force) {
            return 10000;
        }

        $startsAt = $order->showtime?->starts_at;

        if ($startsAt === null) {
            return 0;
        }

        $hours = now()->diffInHours($startsAt, false);

        if ($hours >= (int) config('atutu.cinema.refund.full_hours', 24)) {
            return 10000;
        }

        if ($hours >= (int) config('atutu.cinema.refund.partial_hours', 2)) {
            return (int) config('atutu.cinema.refund.partial_bps', 5000);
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

    private function rowLabel(int $index): string
    {
        $label = '';
        $index++;

        while ($index > 0) {
            $index--;
            $label = chr(65 + ($index % 26)).$label;
            $index = intdiv($index, 26);
        }

        return $label;
    }
}
