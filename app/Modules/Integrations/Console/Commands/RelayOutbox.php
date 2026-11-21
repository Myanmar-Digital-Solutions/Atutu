<?php

namespace App\Modules\Integrations\Console\Commands;

use App\Modules\Integrations\Outbox\Outbox;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use Illuminate\Console\Command;

class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--limit= : Maximum number of events to publish (default: configured batch)}';

    protected $description = 'Publish pending outbox events to the outbound webhook delivery path';

    public function handle(WebhookDispatcher $dispatcher, Outbox $outbox): int
    {
        $limit = $this->option('limit') !== null
            ? max(1, (int) $this->option('limit'))
            : null;

        $published = $dispatcher->relay($limit);

        $this->info(sprintf(
            'Published %d outbox events; %d still pending.',
            $published,
            $outbox->pendingCount(),
        ));

        return self::SUCCESS;
    }
}
