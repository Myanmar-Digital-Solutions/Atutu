<?php

namespace App\Modules\MiniApps\Platform;

/**
 * Stamps a cross-app effect so the record says which mini app asked for it.
 *
 * The broker already holds the intent, but a wallet statement or a loyalty ledger is
 * read on its own; carrying the consumer and the capability into the row's metadata
 * is what lets support answer "who did this" without joining two stores.
 */
final class PlatformAudit
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public static function for(CapabilityRequest $request, array $metadata = []): array
    {
        return $metadata + [
            'platform_app' => $request->consumerSlug ?? 'platform',
            'platform_capability' => $request->capability,
            'platform_request_id' => $request->requestId,
        ];
    }
}
