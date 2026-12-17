<?php

declare(strict_types=1);

namespace App\Modules\Territory\Support;

use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Users\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The territory the current request is acting inside.
 *
 * `EnsureTerritoryAgent` fills it once per request from the signed-in person's own
 * live hold, and the `BelongsToTerritory` scope reads it instead of re-resolving the
 * seat — which is what keeps a `territory_id` typed into a form from ever widening
 * what that person can read.
 *
 * Unlike `SuiteContext`, standing down is the normal case, not an error: most
 * requests on the platform are made by people who are not agents, and an admin or a
 * scheduler never holds a seat at all.
 */
final class TerritoryContext
{
    private ?TerritoryAgent $seat = null;

    /**
     * @var list<int>|null
     */
    private ?array $territoryIds = null;

    public function set(TerritoryAgent $seat): void
    {
        $this->seat = $seat;
        $this->territoryIds = null;
    }

    public function clear(): void
    {
        $this->seat = null;
        $this->territoryIds = null;
    }

    public function has(): bool
    {
        return $this->seat !== null;
    }

    /**
     * @throws HttpException
     */
    public function seat(): TerritoryAgent
    {
        if ($this->seat === null) {
            abort(403, 'You do not represent a territory.');
        }

        return $this->seat;
    }

    public function agentId(): int
    {
        return (int) $this->seat()->id;
    }

    public function territoryId(): int
    {
        return (int) $this->seat()->territory_id;
    }

    public function user(): ?User
    {
        return $this->seat?->user;
    }

    /**
     * The seat's own territory and everything below it, resolved once per request.
     * A seat whose territory row has been deleted sees nothing rather than the
     * whole table, which is the safer way to fail.
     *
     * @return list<int>
     */
    public function territoryIds(): array
    {
        if ($this->seat === null) {
            return [];
        }

        if ($this->territoryIds === null) {
            $territoryId = (int) ($this->seat->territory_id ?? 0);

            $this->territoryIds = $territoryId > 0 ? GeoDivision::subtreeIds([$territoryId]) : [];
        }

        return $this->territoryIds;
    }

    public function canSee(int $territoryId): bool
    {
        return in_array($territoryId, $this->territoryIds(), true);
    }
}
