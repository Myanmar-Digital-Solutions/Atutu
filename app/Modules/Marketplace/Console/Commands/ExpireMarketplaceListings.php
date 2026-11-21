<?php

namespace App\Modules\Marketplace\Console\Commands;

use App\Modules\Marketplace\Models\MarketplaceListing;
use Illuminate\Console\Command;

class ExpireMarketplaceListings extends Command
{
    protected $signature = 'marketplace:expire';

    protected $description = 'Mark marketplace listings whose lifetime has ended as expired';

    public function handle(): int
    {
        $expired = MarketplaceListing::query()
            ->whereIn('status', [MarketplaceListing::STATUS_ACTIVE, MarketplaceListing::STATUS_RESERVED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['status' => MarketplaceListing::STATUS_EXPIRED]);

        $this->info("Expired {$expired} marketplace listing(s).");

        return self::SUCCESS;
    }
}
