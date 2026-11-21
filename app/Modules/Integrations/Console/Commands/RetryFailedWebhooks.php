<?php

namespace App\Modules\Integrations\Console\Commands;

use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use Illuminate\Console\Command;

class RetryFailedWebhooks extends Command
{
    protected $signature = 'webhooks:retry-failed {--limit=50 : Maximum number of deliveries to retry}';

    protected $description = 'Re-queue failed webhook deliveries whose endpoints are still configured';

    public function handle(WebhookDispatcher $dispatcher): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $deliveries = WebhookDelivery::query()
            ->where('status', 'failed')
            ->oldest('id')
            ->limit($limit)
            ->get();

        $retried = 0;

        foreach ($deliveries as $delivery) {
            if ($dispatcher->retry($delivery)) {
                $retried++;
            }
        }

        $this->info('Re-queued '.$retried.' of '.$deliveries->count().' failed webhook deliveries.');

        return self::SUCCESS;
    }
}
