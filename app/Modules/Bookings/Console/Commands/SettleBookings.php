<?php

namespace App\Modules\Bookings\Console\Commands;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Services\StayBookingService;
use App\Modules\Bookings\Services\TicketSalesService;
use Illuminate\Console\Command;

class SettleBookings extends Command
{
    protected $signature = 'bookings:settle {--limit=100 : Maximum number of stays or orders to process}';

    protected $description = 'Complete past stays and settle provider payouts for stays and ticket orders';

    public function handle(StayBookingService $stays, TicketSalesService $tickets): int
    {
        $limit = max(1, (int) ($this->option('limit') ?? 100));

        $completed = 0;

        BookingStay::query()
            ->where('status', BookingStay::STATUS_CONFIRMED)
            ->whereDate('check_out', '<', now()->toDateString())
            ->orderBy('check_out')
            ->limit($limit)
            ->get()
            ->each(function (BookingStay $stay) use ($stays, &$completed): void {
                if ($stay->checked_in_at === null) {
                    $stay->forceFill(['checked_in_at' => $stay->check_in->copy()->setTime(14, 0)]);
                }

                $stay->forceFill([
                    'status' => BookingStay::STATUS_COMPLETED,
                    'checked_out_at' => $stay->checked_out_at ?? $stay->check_out->copy()->setTime(12, 0),
                ])->save();

                $completed++;
                $stays->settle($stay);
            });

        $settledStays = 0;

        BookingStay::query()
            ->where('status', BookingStay::STATUS_COMPLETED)
            ->whereNull('settled_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (BookingStay $stay) use ($stays, &$settledStays): void {
                $stays->settle($stay);
                $settledStays++;
            });

        $settledOrders = 0;

        BookingEvent::query()
            ->where('status', BookingEvent::STATUS_PUBLISHED)
            ->where('starts_at', '<', now())
            ->orderBy('starts_at')
            ->limit($limit)
            ->get()
            ->each(function (BookingEvent $event) use ($tickets, &$settledOrders): void {
                $settledOrders += $tickets->settleEvent($event);

                if ($event->hasEnded()) {
                    $event->forceFill(['status' => BookingEvent::STATUS_ENDED])->save();
                }
            });

        $this->info(sprintf(
            'Completed %d stay(s), settled %d stay(s) and %d ticket order(s).',
            $completed,
            $settledStays,
            $settledOrders,
        ));

        return self::SUCCESS;
    }
}
