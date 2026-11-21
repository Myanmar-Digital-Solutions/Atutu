<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireReview;
use Illuminate\Console\Command;

class ReconcileHireRatings extends Command
{
    protected $signature = 'hire:reconcile-ratings';

    protected $description = 'Repair HireMe! professional rating aggregates from reviews';

    public function handle(): int
    {
        $stats = HireReview::query()
            ->whereNull('hidden_at')
            ->selectRaw('professional_id, COUNT(*) AS total, AVG(rating) AS average')
            ->groupBy('professional_id')
            ->get()
            ->keyBy('professional_id');

        $repaired = 0;

        HireProfile::query()->orderBy('id')->chunkById(200, function ($profiles) use ($stats, &$repaired): void {
            foreach ($profiles as $profile) {
                $row = $stats->get($profile->user_id);
                $average = round((float) ($row->average ?? 0), 2);
                $count = (int) ($row->total ?? 0);

                if (abs((float) $profile->rating_avg - $average) < 0.001
                    && (int) $profile->ratings_count === $count) {
                    continue;
                }

                $profile->forceFill([
                    'rating_avg' => $average,
                    'ratings_count' => $count,
                ])->save();

                $repaired++;
            }
        });

        $this->info("Reconciled {$repaired} HireMe! profile rating(s).");

        return self::SUCCESS;
    }
}
