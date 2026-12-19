<?php

namespace App\Modules\Rewards\Console\Commands;

use App\Modules\Rewards\Services\RewardPointsService;
use App\Modules\Rewards\Services\RewardVoucherService;
use Illuminate\Console\Command;

class ExpireRewardPoints extends Command
{
    protected $signature = 'rewards:expire-points
                            {--points-only : Skip voucher expiry}
                            {--vouchers-only : Skip point batch expiry}';

    protected $description = 'Close City Rewards point batches whose expiry month has passed and lapse dated vouchers';

    public function handle(RewardPointsService $points, RewardVoucherService $vouchers): int
    {
        $expirePoints = ! $this->option('vouchers-only');
        $expireVouchers = ! $this->option('points-only');

        $closed = ['members' => 0, 'batches' => 0, 'points' => 0];
        $lapsed = 0;

        if ($expirePoints) {
            $closed = $points->expireOverdue();

            $this->info(sprintf(
                'Expired %s point(s) from %d batch(es) across %d member(s).',
                number_format($closed['points']),
                $closed['batches'],
                $closed['members'],
            ));
        }

        if ($expireVouchers) {
            $lapsed = $vouchers->expireOverdue();
            $this->info('Lapsed '.$lapsed.' voucher(s).');
        }

        if (! $expirePoints && ! $expireVouchers) {
            $this->warn('Both halves were switched off; nothing ran.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}