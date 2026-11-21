<?php

namespace App\Modules\Cinema\Console\Commands;

use App\Modules\Cinema\Models\CinemaOrder;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Console\Command;

class SendCinemaShowtimeReminders extends Command
{
    protected $signature = 'cinema:showtime-reminders {--hours=3 : Remind within this many hours}';

    protected $description = 'Remind cinema ticket holders about upcoming screenings';

    public function handle(NotificationService $notifications): int
    {
        $now = now();
        $horizon = $now->copy()->addHours(max(1, (int) $this->option('hours')));
        $sent = 0;

        CinemaShowtime::query()
            ->where('status', CinemaShowtime::STATUS_SCHEDULED)
            ->whereNull('reminder_sent_at')
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<=', $horizon)
            ->with(['movie', 'venue'])
            ->orderBy('id')
            ->chunkById(50, function ($showtimes) use ($notifications, $now, &$sent): void {
                foreach ($showtimes as $showtime) {
                    $orders = CinemaOrder::query()
                        ->where('cinema_showtime_id', $showtime->id)
                        ->where('status', CinemaOrder::STATUS_PAID)
                        ->get(['id', 'user_id', 'reference']);

                    $movie = $showtime->movie?->title ?? 'Your movie';
                    $venue = $showtime->venue?->name;
                    $when = $showtime->starts_at?->format('d M Y H:i');

                    foreach ($orders as $order) {
                        $notifications->notify(
                            (int) $order->user_id,
                            'cinema.showtime_reminder',
                            'Your screening starts soon',
                            trim($movie.($venue ? ' at '.$venue : '').' starts '.$when.'. Show your e-ticket at the entrance.'),
                            [
                                'order_id' => $order->id,
                                'reference' => $order->reference,
                                'showtime_id' => $showtime->id,
                                'screen_name' => $showtime->screen_name,
                                'starts_at' => $showtime->starts_at?->toIso8601String(),
                            ],
                        );
                    }

                    $showtime->forceFill(['reminder_sent_at' => $now])->save();
                    $sent++;
                }
            });

        $this->info("Reminded ticket holders for {$sent} showtime(s).");

        return self::SUCCESS;
    }
}
