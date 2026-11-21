<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class ReconcileHireCommissions extends Command
{
    protected $signature = 'hire:reconcile-commissions';

    protected $description = 'Repair or report paid HireMe! invoices whose commission is still pending';

    public function handle(NotificationService $notifications): int
    {
        $now = now();
        $repaired = 0;
        $alerted = 0;

        HireInvoice::query()
            ->where('status', HireInvoice::STATUS_PAID)
            ->where('commission_status', HireInvoice::COMMISSION_PENDING)
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use ($notifications, $now, &$repaired, &$alerted): void {
                foreach ($invoices as $invoice) {
                    $metadata = $invoice->metadata ?? [];

                    if (data_get($metadata, 'settlement') !== null) {
                        $invoice->forceFill([
                            'commission_status' => HireInvoice::COMMISSION_COLLECTED,
                            'commission_collected_at' => $invoice->commission_collected_at
                                ?? $invoice->paid_at
                                ?? $now,
                        ])->save();

                        $repaired++;

                        continue;
                    }

                    $lastAlertAt = data_get($metadata, 'commission_alert_at');

                    if ($lastAlertAt !== null && Carbon::parse($lastAlertAt)->gt($now->copy()->subDay())) {
                        continue;
                    }

                    $metadata['commission_alert_at'] = $now->toIso8601String();
                    $invoice->forceFill(['metadata' => $metadata])->save();

                    $notifications->notifyAdmins(
                        'hire.commission_reconcile',
                        'HireMe! commission drift',
                        'Invoice '.$invoice->number.' is paid but its commission is still pending. Check the wallet ledger.',
                        [
                            'service_request_id' => $invoice->service_request_id,
                            'invoice_id' => $invoice->id,
                            'commission' => (int) $invoice->platform_fee,
                        ],
                    );

                    $alerted++;
                }
            });

        $this->info("Reconciled {$repaired} HireMe! commission(s), alerted admins about {$alerted}.");

        return self::SUCCESS;
    }
}
