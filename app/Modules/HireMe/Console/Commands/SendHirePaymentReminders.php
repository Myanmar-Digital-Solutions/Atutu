<?php

namespace App\Modules\HireMe\Console\Commands;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Console\Command;

class SendHirePaymentReminders extends Command
{
    protected $signature = 'hire:payment-reminders';

    protected $description = 'Remind professionals to confirm payment and customers to pay HireMe! invoices';

    public function handle(NotificationService $notifications): int
    {
        $now = now();

        HireInvoice::query()
            ->where('status', HireInvoice::STATUS_ISSUED)
            ->whereNotNull('due_at')
            ->where('due_at', '<', $now)
            ->update(['status' => HireInvoice::STATUS_OVERDUE]);

        $confirmHours = max(1, (int) config('atutu.hire_me.payment_confirmation_hours', 48));
        $confirmCutoff = $now->copy()->subHours($confirmHours);
        $customerCutoff = $now->copy()->subHours(72);

        $professionalReminders = 0;
        $customerReminders = 0;

        HireInvoice::query()
            ->where('status', HireInvoice::STATUS_PAYMENT_SENT)
            ->whereNull('professional_received_at')
            ->whereNotNull('customer_sent_at')
            ->where('customer_sent_at', '<=', $confirmCutoff)
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use ($notifications, $now, &$professionalReminders): void {
                foreach ($invoices as $invoice) {
                    $metadata = $invoice->metadata ?? [];

                    if (! empty($metadata['reminder_professional_at'])) {
                        continue;
                    }

                    $metadata['reminder_professional_at'] = $now->toIso8601String();
                    $invoice->forceFill(['metadata' => $metadata])->save();

                    $notifications->notify(
                        (int) $invoice->professional_id,
                        'hire.payment_reminder',
                        'HireMe! confirm your payment',
                        'Invoice '.$invoice->number.' was marked paid by the customer. Confirm receipt to settle it.',
                        [
                            'service_request_id' => $invoice->service_request_id,
                            'invoice_id' => $invoice->id,
                            'role' => 'professional',
                        ],
                    );

                    $professionalReminders++;
                }
            });

        HireInvoice::query()
            ->whereIn('status', [HireInvoice::STATUS_ISSUED, HireInvoice::STATUS_OVERDUE])
            ->whereNull('paid_at')
            ->whereNotNull('issued_at')
            ->where('issued_at', '<=', $customerCutoff)
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use ($notifications, $now, &$customerReminders): void {
                foreach ($invoices as $invoice) {
                    $metadata = $invoice->metadata ?? [];

                    if (! empty($metadata['reminder_customer_at'])) {
                        continue;
                    }

                    $metadata['reminder_customer_at'] = $now->toIso8601String();
                    $invoice->forceFill(['metadata' => $metadata])->save();

                    $notifications->notify(
                        (int) $invoice->customer_id,
                        'hire.payment_reminder',
                        'HireMe! invoice still unpaid',
                        'Invoice '.$invoice->number.' for '.number_format((int) $invoice->total)
                            .' '.$invoice->currency.' is still waiting for payment.',
                        [
                            'service_request_id' => $invoice->service_request_id,
                            'invoice_id' => $invoice->id,
                            'role' => 'customer',
                        ],
                    );

                    $customerReminders++;
                }
            });

        $this->info("Sent {$professionalReminders} professional and {$customerReminders} customer HireMe! payment reminder(s).");

        return self::SUCCESS;
    }
}
