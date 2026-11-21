<?php

namespace App\Modules\Wallet\Console\Commands;

use App\Modules\Wallet\Services\RedPacketService;
use App\Modules\Wallet\Services\WalletTransferService;
use Illuminate\Console\Command;

class ExpireWalletActivity extends Command
{
    protected $signature = 'wallet:expire';

    protected $description = 'Return money from expired transfers and unclaimed red packets';

    public function handle(
        WalletTransferService $transfers,
        RedPacketService $redPackets,
    ): int {
        $transferCount = $transfers->expireDue();
        $redPacketCount = $redPackets->expireDue();

        $this->info("Expired {$transferCount} transfer(s) and {$redPacketCount} red packet(s).");

        return self::SUCCESS;
    }
}
