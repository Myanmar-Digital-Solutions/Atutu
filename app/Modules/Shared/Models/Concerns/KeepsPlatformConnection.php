<?php

namespace App\Modules\Shared\Models\Concerns;

/**
 * The account-side half of the schema split.
 *
 * Eloquent hands a related model its parent's connection when the related model
 * names none, so `$ticket->assignee` would read `atutu_business.suite_members`
 * for a seat that lives with the accounts. A model marked with this trait says
 * where it lives once, and the relation then resolves on the platform schema
 * wherever it is reached from.
 */
trait KeepsPlatformConnection
{
    public function initializeKeepsPlatformConnection(): void
    {
        $this->setConnection((string) config('database.default'));
    }
}
