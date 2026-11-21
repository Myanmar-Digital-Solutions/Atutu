<?php

namespace App\Modules\MiniApps\Platform\Contracts;

use App\Modules\MiniApps\Platform\PlatformEvent;

/**
 * A mini app reacting to another mini app's published fact.
 *
 * Subscribers must be idempotent against replay: the same event id can arrive
 * twice when a queued worker retries.
 */
interface PlatformEventSubscriber
{
    /**
     * Event names answered, e.g. `shop.order.paid`.
     *
     * @return list<string>
     */
    public function subscribes(): array;

    public function handle(PlatformEvent $event): void;
}
