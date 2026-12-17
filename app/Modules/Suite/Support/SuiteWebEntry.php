<?php

namespace App\Modules\Suite\Support;

use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The hand-off ticket between a desk that holds a bearer token — the web shell,
 * the mobile app — and the browser suite, which answers to a signed-in session.
 *
 * It exists because the two desks prove identity differently. A member who
 * entered Atutu by OTP or a device code may never have set a merchant password,
 * so without this the Business Suite in a browser would ask them for a
 * credential the platform already knows they do not have.
 *
 * A ticket names exactly one account, spends itself on the first read and dies
 * inside two minutes, so the string that crosses an address bar once is worth
 * nothing the second time anybody asks for it.
 */
class SuiteWebEntry
{
    public const TTL_SECONDS = 120;

    private const PREFIX = 'suite_web_entry:';

    public function issue(User $user, ?int $workspaceId = null): string
    {
        $ticket = bin2hex(random_bytes(32));

        Cache::put($this->key($ticket), [
            'user_id' => (int) $user->id,
            'workspace_id' => $workspaceId === null ? null : (int) $workspaceId,
        ], self::TTL_SECONDS);

        return $ticket;
    }

    /**
     * The account a ticket was cut for, or null when it is spent, forged or stale.
     *
     * @return array{user_id: int, workspace_id: int|null}|null
     */
    public function consume(string $ticket): ?array
    {
        $payload = Cache::pull($this->key($ticket));

        if (! is_array($payload) || ! isset($payload['user_id'])) {
            return null;
        }

        return ['user_id' => (int) $payload['user_id'], 'workspace_id' => $payload['workspace_id'] ?? null];
    }

    private function key(string $ticket): string
    {
        // The ticket itself is the credential, so the store only ever holds a
        // digest of it — a reader of the cache table or the file bucket cannot
        // spend a ticket they found there.
        return self::PREFIX.hash('sha256', $ticket);
    }
}
