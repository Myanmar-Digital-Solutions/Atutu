<?php

namespace App\Modules\Mingalarpar\Console\Commands;

use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use Illuminate\Console\Command;

class MaintainMarket extends Command
{
    protected $signature = 'mingalarpar:market:maintain';

    protected $description = 'Publish due marketplace offers, expire finished offers and close stale coupons';

    public function handle(MarketRedemptionService $redemptions): int
    {
        $now = now();

        $published = MarketOffer::query()
            ->where('status', MarketOffer::STATUS_SCHEDULED)
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->update([
                'status' => MarketOffer::STATUS_PUBLISHED,
                'published_at' => $now,
                'updated_at' => $now,
            ]);

        $expired = MarketOffer::query()
            ->whereIn('status', [MarketOffer::STATUS_PUBLISHED, MarketOffer::STATUS_SCHEDULED])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->update([
                'status' => MarketOffer::STATUS_EXPIRED,
                'updated_at' => $now,
            ]);

        $coupons = $redemptions->expireOverdue();

        $this->info("Published {$published}, expired {$expired} offer(s), expired {$coupons} coupon(s).");

        return self::SUCCESS;
    }
}
