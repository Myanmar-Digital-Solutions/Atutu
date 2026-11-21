<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireServiceRequest;
use Illuminate\Console\Command;

class ExpireHireActivity extends Command
{
    protected $signature = 'hire:expire';

    protected $description = 'Expire stale HireMe! offers, bids and unassigned requests';

    public function handle(): int
    {
        $now = now();

        $offers = HireOffer::query()
            ->where('status', HireOffer::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->update(['status' => HireOffer::STATUS_EXPIRED]);

        $bids = HireBid::query()
            ->where('status', HireBid::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->update([
                'status' => HireBid::STATUS_WITHDRAWN,
                'withdrawn_at' => $now,
            ]);

        $requests = HireServiceRequest::query()
            ->where('status', HireServiceRequest::STATUS_OPEN)
            ->whereNull('accepted_offer_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->update([
                'status' => HireServiceRequest::STATUS_EXPIRED,
                'last_activity_at' => $now,
            ]);

        if ($requests > 0) {
            HireOffer::query()
                ->whereIn('request_id', HireServiceRequest::query()
                    ->where('status', HireServiceRequest::STATUS_EXPIRED)
                    ->where('last_activity_at', '>=', $now->copy()->subMinute())
                    ->select('id'))
                ->where('status', HireOffer::STATUS_PENDING)
                ->update(['status' => HireOffer::STATUS_EXPIRED]);
        }

        $this->info("Expired {$offers} offer(s), {$bids} application(s), {$requests} request(s).");

        return self::SUCCESS;
    }
}
