<?php

namespace App\Modules\PointBid\Console\Commands;

use App\Modules\PointBid\Services\AuctionService;
use App\Modules\PointBid\Services\PredictionService;
use App\Modules\PointBid\Services\PrivateTransactionService;
use Illuminate\Console\Command;

class ExpirePointBid extends Command
{
    protected $signature = 'pointbid:expire';

    protected $description = 'Close due auctions and predictions, expire overdue dual confirmations and refund unresolved stakes';

    public function handle(
        PrivateTransactionService $transactions,
        PredictionService $predictions,
        AuctionService $auctions,
    ): int {
        $auctionsClosed = $auctions->closeDue();
        $expired = $transactions->expireDue();
        $closed = $predictions->closeDue();
        $refunded = $predictions->refundStale();
        $warned = $auctions->notifyEndingSoon();

        $this->info("Closed {$auctionsClosed} auction(s).");
        $this->info("Expired {$expired} dual-confirmation transaction(s).");
        $this->info("Closed {$closed} prediction(s).");
        $this->info("Refunded {$refunded} unresolvable prediction(s).");
        $this->info("Warned {$warned} ending auction(s).");

        return self::SUCCESS;
    }
}
