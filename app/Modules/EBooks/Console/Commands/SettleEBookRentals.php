<?php

namespace App\Modules\EBooks\Console\Commands;

use App\Modules\EBooks\Services\EBookRentalService;
use App\Modules\EBooks\Services\EBookSeriesService;
use Illuminate\Console\Command;

/**
 * The fortnight clock for borrowed books, and the dawn release for serialised chapters.
 *
 * Both belong in one command because both are "time did something a reader is waiting for":
 * a collection the member was promised on a schedule, and a chapter written the night before
 * that should appear without anyone at a keyboard. Running them together keeps a single
 * every-few-minutes job instead of two lines in the schedule.
 */
class SettleEBookRentals extends Command
{
    protected $signature = 'ebooks:settle-rentals
        {--limit=60 : How many due borrowings to settle in one pass}
        {--chapters=100 : How many scheduled episodes to publish in one pass}
        {--no-chapters : Skip the serialiser, for a run that only collects money}';

    protected $description = 'Remind, collect and close overdue e-book borrowings, and publish due serial chapters';

    public function handle(EBookRentalService $rentals, EBookSeriesService $series): int
    {
        if (! (bool) config('atutu.ebooks.enabled', true)) {
            $this->warn('The e-book shelf is switched off; nothing to settle.');

            return self::SUCCESS;
        }

        $result = $rentals->settleDue(max(1, (int) $this->option('limit')));

        $this->info('Borrowings: '.$result['reminded'].' reminded, '.$result['billed'].' collected, '.$result['expired'].' closed.');

        if ($this->option('no-chapters')) {
            return self::SUCCESS;
        }

        $published = $series->publishDue(max(1, (int) $this->option('chapters')));

        $this->info('Chapters: '.$published['published'].' published.');

        return self::SUCCESS;
    }
}
